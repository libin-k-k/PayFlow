package delivery

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

const (
	StatusPending        = "PENDING"
	StatusInFlight       = "IN_FLIGHT"
	StatusRetryScheduled = "RETRY_SCHEDULED"
	StatusDelivered      = "DELIVERED"
	StatusDeadLettered   = "DEAD_LETTERED"
	StatusAccepted       = "ACCEPTED"

	EndpointActive   = "ACTIVE"
	EndpointDisabled = "DISABLED"

	snapshotMagic     = "PFWH1"
	minStateKeyLength = 32
)

var (
	ErrStoreClosed             = errors.New("webhook store is closed")
	ErrEndpointNotFound        = errors.New("webhook endpoint not found")
	ErrEndpointForbidden       = errors.New("webhook endpoint does not belong to merchant")
	ErrArbitraryTarget         = errors.New("dispatch must not include target_url or secret")
	ErrStateKeyRequired        = errors.New("WEBHOOK_STATE_KEY is required")
	ErrStateKeyWeak            = errors.New("WEBHOOK_STATE_KEY is too weak")
	ErrStateKeyPreviousInvalid = errors.New("WEBHOOK_STATE_KEY_PREVIOUS is invalid")
	errStateDecryptFailed      = errors.New("webhook state file could not be decrypted")
)

// Record is the durable delivery state for one event_id.
// Secret is stored so a worker can sign retries after a restart.
// Callers must never log Secret or return it from inspection APIs.
type Record struct {
	EventID       string          `json:"event_id"`
	MerchantID    string          `json:"merchant_id"`
	EndpointID    string          `json:"endpoint_id"`
	EventType     string          `json:"event_type"`
	TargetURL     string          `json:"target_url"`
	Secret        string          `json:"secret"`
	Payload       json.RawMessage `json:"payload"`
	RequestID     string          `json:"request_id,omitempty"`
	CorrelationID string          `json:"correlation_id,omitempty"`
	Status        string          `json:"status"`
	Attempts      int             `json:"attempts"`
	HTTPStatus    int             `json:"http_status,omitempty"`
	LastError     string          `json:"last_error,omitempty"`
	NextRetryAt   time.Time       `json:"next_retry_at"`
	LeaseUntil    time.Time       `json:"lease_until,omitempty"`
	LeaseOwner    string          `json:"lease_owner,omitempty"`
	ReplayCount   int             `json:"replay_count"`
	CreatedAt     time.Time       `json:"created_at"`
	UpdatedAt     time.Time       `json:"updated_at"`
	CompletedAt   time.Time       `json:"completed_at,omitempty"`
	DeadAt        time.Time       `json:"dead_at,omitempty"`
}

// Endpoint is a merchant-owned webhook destination registered by Laravel.
// Secret stays in the store and is never returned from inspection APIs.
type Endpoint struct {
	ID         string    `json:"id"`
	MerchantID string    `json:"merchant_id"`
	URL        string    `json:"url"`
	Secret     string    `json:"secret"`
	Status     string    `json:"status"`
	UpdatedAt  time.Time `json:"updated_at"`
}

func (r Record) clone() Record {
	out := r
	if r.Payload != nil {
		out.Payload = append(json.RawMessage(nil), r.Payload...)
	}
	return out
}

func (r Record) terminal() bool {
	return r.Status == StatusDelivered || r.Status == StatusDeadLettered
}

func (r Record) due(now time.Time) bool {
	switch r.Status {
	case StatusPending, StatusRetryScheduled:
		return !r.NextRetryAt.After(now)
	case StatusInFlight:
		return !r.LeaseUntil.IsZero() && !r.LeaseUntil.After(now)
	default:
		return false
	}
}

// Store persists webhook delivery state and registered endpoints.
// Claim must be atomic for a given event_id.
type Store interface {
	Claim(rec Record) (existing Record, claimed bool, err error)
	Get(eventID string) (Record, bool, error)
	ClaimDue(now time.Time, lease time.Duration, owner string) (Record, bool, error)
	Save(rec Record) error
	ListDLQ() ([]Record, error)
	BeginReplay(eventID string, now time.Time) (Record, error)
	PutEndpoint(ep Endpoint) error
	GetEndpoint(id string) (Endpoint, bool, error)
	Close() error
}

type memoryStore struct {
	mu        sync.Mutex
	records   map[string]Record
	endpoints map[string]Endpoint
	closed    bool
	persist   func(fileSnapshot) error
}

func NewMemoryStore() Store {
	return &memoryStore{
		records:   make(map[string]Record),
		endpoints: make(map[string]Endpoint),
	}
}

func (s *memoryStore) Claim(rec Record) (Record, bool, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return Record{}, false, ErrStoreClosed
	}
	if existing, ok := s.records[rec.EventID]; ok {
		return existing.clone(), false, nil
	}
	s.records[rec.EventID] = rec.clone()
	if err := s.flushLocked(); err != nil {
		delete(s.records, rec.EventID)
		return Record{}, false, err
	}
	return rec.clone(), true, nil
}

func (s *memoryStore) Get(eventID string) (Record, bool, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return Record{}, false, ErrStoreClosed
	}
	rec, ok := s.records[eventID]
	if !ok {
		return Record{}, false, nil
	}
	return rec.clone(), true, nil
}

func (s *memoryStore) ClaimDue(now time.Time, lease time.Duration, owner string) (Record, bool, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return Record{}, false, ErrStoreClosed
	}

	var chosen string
	var chosenAt time.Time
	for id, rec := range s.records {
		if !rec.due(now) {
			continue
		}
		if chosen == "" || rec.NextRetryAt.Before(chosenAt) {
			chosen = id
			chosenAt = rec.NextRetryAt
		}
	}
	if chosen == "" {
		return Record{}, false, nil
	}

	rec := s.records[chosen]
	rec.Status = StatusInFlight
	rec.LeaseOwner = owner
	rec.LeaseUntil = now.Add(lease)
	rec.UpdatedAt = now
	s.records[chosen] = rec
	if err := s.flushLocked(); err != nil {
		return Record{}, false, err
	}
	return rec.clone(), true, nil
}

func (s *memoryStore) Save(rec Record) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return ErrStoreClosed
	}
	s.records[rec.EventID] = rec.clone()
	return s.flushLocked()
}

func (s *memoryStore) ListDLQ() ([]Record, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return nil, ErrStoreClosed
	}
	items := make([]Record, 0)
	for _, rec := range s.records {
		if rec.Status == StatusDeadLettered {
			items = append(items, rec.clone())
		}
	}
	return items, nil
}

func (s *memoryStore) BeginReplay(eventID string, now time.Time) (Record, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return Record{}, ErrStoreClosed
	}
	rec, ok := s.records[eventID]
	if !ok || rec.Status != StatusDeadLettered {
		return Record{}, ErrDLQEventNotFound
	}
	rec.ReplayCount++
	rec.Status = StatusPending
	rec.NextRetryAt = now
	rec.LeaseUntil = time.Time{}
	rec.LeaseOwner = ""
	rec.UpdatedAt = now
	s.records[eventID] = rec
	if err := s.flushLocked(); err != nil {
		return Record{}, err
	}
	return rec.clone(), nil
}

func (s *memoryStore) PutEndpoint(ep Endpoint) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return ErrStoreClosed
	}
	s.endpoints[ep.ID] = ep
	return s.flushLocked()
}

func (s *memoryStore) GetEndpoint(id string) (Endpoint, bool, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed {
		return Endpoint{}, false, ErrStoreClosed
	}
	ep, ok := s.endpoints[id]
	return ep, ok, nil
}

func (s *memoryStore) Close() error {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.closed = true
	return nil
}

func (s *memoryStore) flushLocked() error {
	if s.persist == nil {
		return nil
	}
	snap := fileSnapshot{
		Records:   make(map[string]Record, len(s.records)),
		Endpoints: make(map[string]Endpoint, len(s.endpoints)),
	}
	for id, rec := range s.records {
		snap.Records[id] = rec.clone()
	}
	for id, ep := range s.endpoints {
		snap.Endpoints[id] = ep
	}
	return s.persist(snap)
}

type fileSnapshot struct {
	Records   map[string]Record   `json:"records"`
	Endpoints map[string]Endpoint `json:"endpoints,omitempty"`
}

// OpenFileStore loads durable delivery state from path.
// Tests may use this unencrypted opener. The running service encrypts the file.
func OpenFileStore(path string) (Store, error) {
	return openFileStore(path, nil, nil)
}

// OpenEncryptedFileStore writes AES-GCM snapshots. The file contains webhook
// signing secrets and is written with mode 0600.
func OpenEncryptedFileStore(path string, key []byte) (Store, error) {
	return openEncryptedFileStore(path, key, nil)
}

func openEncryptedFileStore(path string, key, previous []byte) (Store, error) {
	if err := validateStateKey(string(key)); err != nil {
		return nil, err
	}
	if len(previous) > 0 {
		if err := validateStateKey(string(previous)); err != nil {
			return nil, ErrStateKeyPreviousInvalid
		}
	}
	return openFileStore(path, key, previous)
}

func openFileStore(path string, key, previous []byte) (Store, error) {
	if path == "" {
		return nil, errors.New("webhook state path is required")
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return nil, err
	}

	store := &memoryStore{
		records:   make(map[string]Record),
		endpoints: make(map[string]Endpoint),
	}
	raw, err := os.ReadFile(path)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	if len(raw) > 0 {
		plain, err := decodeSnapshot(raw, key, previous)
		if err != nil {
			return nil, err
		}
		var snap fileSnapshot
		if err := json.Unmarshal(plain, &snap); err != nil {
			return nil, err
		}
		for id, rec := range snap.Records {
			store.records[id] = rec.clone()
		}
		for id, ep := range snap.Endpoints {
			store.endpoints[id] = ep
		}
	}

	store.persist = func(snap fileSnapshot) error {
		return writeSnapshot(path, snap, key)
	}
	return store, nil
}

func writeSnapshot(path string, snap fileSnapshot, key []byte) error {
	payload, err := json.Marshal(snap)
	if err != nil {
		return err
	}
	if len(key) > 0 {
		payload, err = sealSnapshot(key, payload)
		if err != nil {
			return err
		}
	}
	tmp := path + ".tmp"
	f, err := os.OpenFile(tmp, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	if _, err := f.Write(payload); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)
		return err
	}
	if err := f.Sync(); err != nil {
		_ = f.Close()
		_ = os.Remove(tmp)
		return err
	}
	if err := f.Close(); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	if err := os.Rename(tmp, path); err != nil {
		return err
	}
	return os.Chmod(path, 0o600)
}

func decodeSnapshot(raw []byte, keys ...[]byte) ([]byte, error) {
	if len(raw) > 0 && raw[0] == '{' {
		return raw, nil
	}
	tried := 0
	var last error
	for _, key := range keys {
		if len(key) == 0 {
			continue
		}
		tried++
		plain, err := openSnapshot(key, raw)
		if err == nil {
			return plain, nil
		}
		if !errors.Is(err, errStateDecryptFailed) {
			return nil, err
		}
		last = err
	}
	if tried == 0 {
		return nil, errors.New("encrypted webhook state requires WEBHOOK_STATE_KEY")
	}
	if last != nil {
		return nil, last
	}
	return nil, errStateDecryptFailed
}

func sealSnapshot(key, plain []byte) ([]byte, error) {
	gcm, err := snapshotGCM(key)
	if err != nil {
		return nil, err
	}
	nonce := make([]byte, gcm.NonceSize())
	if _, err := io.ReadFull(rand.Reader, nonce); err != nil {
		return nil, err
	}
	sealed := gcm.Seal(nil, nonce, plain, nil)
	out := make([]byte, 0, len(snapshotMagic)+len(nonce)+len(sealed))
	out = append(out, snapshotMagic...)
	out = append(out, nonce...)
	out = append(out, sealed...)
	return out, nil
}

func openSnapshot(key, raw []byte) ([]byte, error) {
	if !strings.HasPrefix(string(raw), snapshotMagic) {
		return nil, errors.New("webhook state file is corrupt")
	}
	gcm, err := snapshotGCM(key)
	if err != nil {
		return nil, err
	}
	rest := raw[len(snapshotMagic):]
	if len(rest) < gcm.NonceSize() {
		return nil, errors.New("webhook state file is corrupt")
	}
	nonce, sealed := rest[:gcm.NonceSize()], rest[gcm.NonceSize():]
	plain, err := gcm.Open(nil, nonce, sealed, nil)
	if err != nil {
		return nil, errStateDecryptFailed
	}
	return plain, nil
}

func snapshotGCM(key []byte) (cipher.AEAD, error) {
	sum := sha256.Sum256(key)
	block, err := aes.NewCipher(sum[:])
	if err != nil {
		return nil, err
	}
	return cipher.NewGCM(block)
}

func validateStateKey(key string) error {
	key = strings.TrimSpace(key)
	if key == "" {
		return ErrStateKeyRequired
	}
	if len(key) < minStateKeyLength || strings.HasPrefix(strings.ToLower(key), "change-me") {
		return ErrStateKeyWeak
	}
	return nil
}

// OpenStoreFromEnv opens the durable encrypted store used by the running service.
// When REDIS_HOST is set, state is shared through Redis so more than one
// webhook-engine instance can claim the same event safely. Production requires
// Redis. Local tests may still use the encrypted file store.
func OpenStoreFromEnv(getenv func(string) string) (Store, error) {
	key := strings.TrimSpace(getenv("WEBHOOK_STATE_KEY"))
	if err := validateStateKey(key); err != nil {
		return nil, err
	}
	previous := strings.TrimSpace(getenv("WEBHOOK_STATE_KEY_PREVIOUS"))
	var previousKey []byte
	if previous != "" {
		if err := validateStateKey(previous); err != nil {
			return nil, ErrStateKeyPreviousInvalid
		}
		previousKey = []byte(previous)
	}

	if addr := redisAddrFromEnv(getenv); addr != "" {
		password := getenv("REDIS_PASSWORD")
		if getenv("APP_ENV") == "production" && strings.TrimSpace(password) == "" {
			return nil, errors.New("REDIS_PASSWORD is required in production")
		}
		return OpenRedisStore(addr, password, []byte(key), previousKey)
	}
	if getenv("APP_ENV") == "production" {
		return nil, errors.New("REDIS_HOST is required in production")
	}

	path := getenv("WEBHOOK_STATE_PATH")
	if path == "" {
		path = "data/webhook-state.json"
	}
	return openEncryptedFileStore(path, []byte(key), previousKey)
}
