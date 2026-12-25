package delivery

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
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
)

var ErrStoreClosed = errors.New("webhook store is closed")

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

// Store persists webhook delivery state. Claim must be atomic for a given event_id.
type Store interface {
	Claim(rec Record) (existing Record, claimed bool, err error)
	Get(eventID string) (Record, bool, error)
	ClaimDue(now time.Time, lease time.Duration, owner string) (Record, bool, error)
	Save(rec Record) error
	ListDLQ() ([]Record, error)
	BeginReplay(eventID string, now time.Time) (Record, error)
	Close() error
}

type memoryStore struct {
	mu      sync.Mutex
	records map[string]Record
	closed  bool
	persist func(map[string]Record) error
}

func NewMemoryStore() Store {
	return &memoryStore{records: make(map[string]Record)}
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
	snapshot := make(map[string]Record, len(s.records))
	for id, rec := range s.records {
		snapshot[id] = rec.clone()
	}
	return s.persist(snapshot)
}

type fileSnapshot struct {
	Records map[string]Record `json:"records"`
}

// OpenFileStore loads durable delivery state from path.
// The file contains webhook signing secrets and is written with mode 0600.
func OpenFileStore(path string) (Store, error) {
	if path == "" {
		return nil, errors.New("webhook state path is required")
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return nil, err
	}

	store := &memoryStore{records: make(map[string]Record)}
	raw, err := os.ReadFile(path)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	if len(raw) > 0 {
		var snap fileSnapshot
		if err := json.Unmarshal(raw, &snap); err != nil {
			return nil, err
		}
		for id, rec := range snap.Records {
			store.records[id] = rec.clone()
		}
	}

	store.persist = func(records map[string]Record) error {
		return writeSnapshot(path, records)
	}
	return store, nil
}

func writeSnapshot(path string, records map[string]Record) error {
	payload, err := json.Marshal(fileSnapshot{Records: records})
	if err != nil {
		return err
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
	return os.Rename(tmp, path)
}

// OpenStoreFromEnv opens the durable file store used by the running service.
// Production refuses to start without WEBHOOK_STATE_PATH.
func OpenStoreFromEnv(getenv func(string) string) (Store, error) {
	path := getenv("WEBHOOK_STATE_PATH")
	if path == "" {
		if getenv("APP_ENV") == "production" {
			return nil, errors.New("WEBHOOK_STATE_PATH is required in production")
		}
		path = "data/webhook-state.json"
	}
	return OpenFileStore(path)
}
