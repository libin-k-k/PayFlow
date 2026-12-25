package scoring

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"log/slog"
	"net/netip"
	"os"
	"strconv"
	"strings"
	"sync"
	"time"
)

type Decision string

const (
	DecisionApprove      Decision = "approve"
	DecisionManualReview Decision = "manual_review"
	DecisionReject       Decision = "reject"
)

const (
	defaultVelocityWindow     = 60 * time.Second
	defaultVelocityLimit      = 5
	defaultDuplicateWindow    = 30 * time.Second
	defaultMaxIPEntries       = 10000
	defaultMaxFingerprints    = 10000
	minFingerprintSecretBytes = 32
	devFingerprintSecret      = "dev-only-risk-fingerprint-key-not-for-prod"
)

type EvaluationRequest struct {
	MerchantID    string `json:"merchant_id"`
	AmountMinor   int64  `json:"amount_minor"`
	Currency      string `json:"currency"`
	IPAddress     string `json:"ip_address"`
	CustomerEmail string `json:"customer_email,omitempty"`
	RequestID     string `json:"request_id,omitempty"`
	CorrelationID string `json:"correlation_id,omitempty"`
}

type TriggeredRule struct {
	Code   string `json:"code"`
	Weight int    `json:"weight"`
	Detail string `json:"detail"`
}

type EvaluationResponse struct {
	Decision    Decision        `json:"decision"`
	Score       int             `json:"score"`
	Reasons     []TriggeredRule `json:"reasons"`
	EvaluatedAt time.Time       `json:"evaluated_at"`
}

// Config controls scoring windows, memory bounds, and the fingerprint HMAC key.
type Config struct {
	VelocityWindow      time.Duration
	VelocityLimit       int
	DuplicateWindow     time.Duration
	MaxIPEntries        int
	MaxFingerprints     int
	FingerprintSecret   string
	PreviousFingerprint string
}

func (c Config) withDefaults() Config {
	if c.VelocityWindow <= 0 {
		c.VelocityWindow = defaultVelocityWindow
	}
	if c.VelocityLimit <= 0 {
		c.VelocityLimit = defaultVelocityLimit
	}
	if c.DuplicateWindow <= 0 {
		c.DuplicateWindow = defaultDuplicateWindow
	}
	if c.MaxIPEntries <= 0 {
		c.MaxIPEntries = defaultMaxIPEntries
	}
	if c.MaxFingerprints <= 0 {
		c.MaxFingerprints = defaultMaxFingerprints
	}
	if c.FingerprintSecret == "" {
		c.FingerprintSecret = devFingerprintSecret
	}
	return c
}

// LoadConfig reads risk-engine settings. The fingerprint secret is required
// and must not be a placeholder.
func LoadConfig(getenv func(string) string) (Config, error) {
	if getenv == nil {
		getenv = os.Getenv
	}
	secret := strings.TrimSpace(getenv("RISK_FINGERPRINT_SECRET"))
	if err := validateFingerprintSecret(secret); err != nil {
		return Config{}, err
	}
	previous := strings.TrimSpace(getenv("RISK_FINGERPRINT_SECRET_PREVIOUS"))
	if previous != "" {
		if err := validateFingerprintSecret(previous); err != nil {
			return Config{}, errors.New("RISK_FINGERPRINT_SECRET_PREVIOUS is invalid")
		}
	}

	cfg := Config{
		FingerprintSecret:   secret,
		PreviousFingerprint: previous,
	}
	if v, err := strconv.Atoi(getenv("RISK_VELOCITY_LIMIT")); err == nil {
		cfg.VelocityLimit = v
	}
	if v, err := strconv.Atoi(getenv("RISK_MAX_IP_ENTRIES")); err == nil {
		cfg.MaxIPEntries = v
	}
	if v, err := strconv.Atoi(getenv("RISK_MAX_FINGERPRINT_ENTRIES")); err == nil {
		cfg.MaxFingerprints = v
	}
	if v, err := time.ParseDuration(getenv("RISK_VELOCITY_WINDOW")); err == nil {
		cfg.VelocityWindow = v
	}
	if v, err := time.ParseDuration(getenv("RISK_DUPLICATE_WINDOW")); err == nil {
		cfg.DuplicateWindow = v
	}
	return cfg.withDefaults(), nil
}

func validateFingerprintSecret(secret string) error {
	if len(secret) < minFingerprintSecretBytes {
		return errors.New("RISK_FINGERPRINT_SECRET must be at least 32 bytes")
	}
	lower := strings.ToLower(secret)
	if strings.HasPrefix(lower, "change-me") || strings.Contains(lower, "dev-only") {
		return errors.New("RISK_FINGERPRINT_SECRET is still a placeholder")
	}
	return nil
}

type ipRecord struct {
	hits []time.Time
}

type fingerprintRecord struct {
	seenAt time.Time
}

type Evaluator struct {
	mu              sync.Mutex
	ipHits          map[string]ipRecord
	fingerprints    map[string]fingerprintRecord
	velocityWindow  time.Duration
	velocityLimit   int
	duplicateWindow time.Duration
	maxIPEntries    int
	maxFingerprints int
	secret          []byte
	previousSecret  []byte
	now             func() time.Time
	windows         *redisWindows
}

// NewEvaluator builds an evaluator with development defaults.
// The running service must use NewEvaluatorFromEnv.
func NewEvaluator() *Evaluator {
	return NewEvaluatorWithConfig(Config{})
}

func NewEvaluatorFromEnv(getenv func(string) string) (*Evaluator, error) {
	cfg, err := LoadConfig(getenv)
	if err != nil {
		return nil, err
	}
	eval := NewEvaluatorWithConfig(cfg)
	addr := redisAddrFromEnv(getenv)
	if addr == "" {
		if getenv("APP_ENV") == "production" {
			return nil, errors.New("REDIS_HOST is required in production")
		}
		return eval, nil
	}
	password := getenv("REDIS_PASSWORD")
	if getenv("APP_ENV") == "production" && strings.TrimSpace(password) == "" {
		return nil, errors.New("REDIS_PASSWORD is required in production")
	}
	windows, err := openRedisWindows(addr, password)
	if err != nil {
		return nil, err
	}
	eval.windows = windows
	return eval, nil
}

func NewEvaluatorWithConfig(cfg Config) *Evaluator {
	cfg = cfg.withDefaults()
	var previous []byte
	if cfg.PreviousFingerprint != "" {
		previous = []byte(cfg.PreviousFingerprint)
	}
	return &Evaluator{
		ipHits:          make(map[string]ipRecord),
		fingerprints:    make(map[string]fingerprintRecord),
		velocityWindow:  cfg.VelocityWindow,
		velocityLimit:   cfg.VelocityLimit,
		duplicateWindow: cfg.DuplicateWindow,
		maxIPEntries:    cfg.MaxIPEntries,
		maxFingerprints: cfg.MaxFingerprints,
		secret:          []byte(cfg.FingerprintSecret),
		previousSecret:  previous,
		now:             time.Now,
	}
}

func (e *Evaluator) Evaluate(req EvaluationRequest) EvaluationResponse {
	started := time.Now()
	now := e.now().UTC()
	score := 0
	reasons := make([]TriggeredRule, 0, 4)

	if req.AmountMinor >= 5000000 {
		score += 40
		reasons = append(reasons, TriggeredRule{
			Code:   "HIGH_AMOUNT",
			Weight: 40,
			Detail: "Transaction amount meets or exceeds high-value threshold (5000000 minor units).",
		})
	} else if req.AmountMinor >= 1000000 {
		score += 20
		reasons = append(reasons, TriggeredRule{
			Code:   "ELEVATED_AMOUNT",
			Weight: 20,
			Detail: "Transaction amount meets or exceeds elevated threshold (1000000 minor units).",
		})
	}

	ip, ipState := normalizeIP(req.IPAddress)
	switch ipState {
	case ipMissing:
		score += 15
		reasons = append(reasons, TriggeredRule{
			Code:   "MISSING_CLIENT_IP",
			Weight: 15,
			Detail: "Client IP address was not supplied.",
		})
	case ipInvalid:
		score += 15
		reasons = append(reasons, TriggeredRule{
			Code:   "INVALID_CLIENT_IP",
			Weight: 15,
			Detail: "Client IP address was not a valid IP address.",
		})
	default:
		count, err := e.recordIP(ip, now)
		if err != nil {
			score = 100
			reasons = append(reasons, TriggeredRule{
				Code:   "RISK_STORE_UNAVAILABLE",
				Weight: 100,
				Detail: "Velocity store is unavailable.",
			})
		} else if count > e.velocityLimit {
			score += 45
			reasons = append(reasons, TriggeredRule{
				Code:   "IP_VELOCITY_EXCEEDED",
				Weight: 45,
				Detail: fmt.Sprintf("IP exceeded %d attempts within %s.", e.velocityLimit, e.velocityWindow),
			})
		}
	}

	if req.MerchantID != "" && req.AmountMinor > 0 {
		canonical := canonicalFingerprint(req)
		currentKey := fingerprintKey(e.secret, canonical)
		duplicate, err := e.recordFingerprint(currentKey, now)
		if err != nil {
			score = 100
			reasons = append(reasons, TriggeredRule{
				Code:   "RISK_STORE_UNAVAILABLE",
				Weight: 100,
				Detail: "Duplicate detection store is unavailable.",
			})
		} else {
			if !duplicate && len(e.previousSecret) > 0 {
				duplicate, err = e.fingerprintSeen(fingerprintKey(e.previousSecret, canonical), now)
				if err != nil {
					score = 100
					reasons = append(reasons, TriggeredRule{
						Code:   "RISK_STORE_UNAVAILABLE",
						Weight: 100,
						Detail: "Duplicate detection store is unavailable.",
					})
				}
			}
			if duplicate {
				score += 35
				reasons = append(reasons, TriggeredRule{
					Code:   "DUPLICATE_FINGERPRINT",
					Weight: 35,
					Detail: "Matching merchant, customer, and amount observed within duplicate detection window.",
				})
			}
		}
	}

	if score > 100 {
		score = 100
	}

	decision := DecisionApprove
	if score >= 70 {
		decision = DecisionReject
	} else if score >= 40 {
		decision = DecisionManualReview
	}

	slog.Info("risk evaluation completed",
		"service", "risk-engine",
		"operation", "evaluate_risk",
		"request_id", req.RequestID,
		"correlation_id", req.CorrelationID,
		"score", score,
		"result", string(decision),
		"duration_ms", time.Since(started).Milliseconds(),
	)

	return EvaluationResponse{
		Decision:    decision,
		Score:       score,
		Reasons:     reasons,
		EvaluatedAt: now,
	}
}

func (e *Evaluator) recordIP(ip string, now time.Time) (int, error) {
	if e.windows != nil {
		return e.windows.hitIP(ip, now, e.velocityWindow)
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	e.evictLocked(now)
	rec := e.ipHits[ip]
	recent := pruneTimes(rec.hits, now.Add(-e.velocityWindow))
	recent = append(recent, now)
	e.ipHits[ip] = ipRecord{hits: recent}
	e.enforceCapsLocked()
	return len(recent), nil
}

func (e *Evaluator) recordFingerprint(key string, now time.Time) (bool, error) {
	if e.windows != nil {
		return e.windows.seenFingerprint(key, now, e.duplicateWindow)
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	e.evictLocked(now)
	duplicate := e.fingerprintSeenLocked(key, now)
	e.fingerprints[key] = fingerprintRecord{seenAt: now}
	e.enforceCapsLocked()
	return duplicate, nil
}

func (e *Evaluator) fingerprintSeen(key string, now time.Time) (bool, error) {
	if e.windows != nil {
		existing, err := e.windows.client.Do("GET", "payflow:risk:fp:"+key)
		if err != nil {
			return false, err
		}
		return existing != nil, nil
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	return e.fingerprintSeenLocked(key, now), nil
}

func (e *Evaluator) fingerprintSeenLocked(key string, now time.Time) bool {
	rec, ok := e.fingerprints[key]
	return ok && now.Sub(rec.seenAt) <= e.duplicateWindow
}

func (e *Evaluator) evictLocked(now time.Time) {
	ipCutoff := now.Add(-e.velocityWindow)
	for ip, rec := range e.ipHits {
		recent := pruneTimes(rec.hits, ipCutoff)
		if len(recent) == 0 {
			delete(e.ipHits, ip)
			continue
		}
		e.ipHits[ip] = ipRecord{hits: recent}
	}

	fpCutoff := now.Add(-e.duplicateWindow)
	for key, rec := range e.fingerprints {
		if rec.seenAt.Before(fpCutoff) {
			delete(e.fingerprints, key)
		}
	}
}

func (e *Evaluator) enforceCapsLocked() {
	for len(e.ipHits) > e.maxIPEntries {
		e.evictOldestIPLocked()
	}
	for len(e.fingerprints) > e.maxFingerprints {
		e.evictOldestFingerprintLocked()
	}
}

func (e *Evaluator) evictOldestIPLocked() {
	var oldestKey string
	var oldestAt time.Time
	for key, rec := range e.ipHits {
		last := rec.hits[len(rec.hits)-1]
		if oldestKey == "" || last.Before(oldestAt) {
			oldestKey = key
			oldestAt = last
		}
	}
	if oldestKey != "" {
		delete(e.ipHits, oldestKey)
	}
}

func (e *Evaluator) evictOldestFingerprintLocked() {
	var oldestKey string
	var oldestAt time.Time
	for key, rec := range e.fingerprints {
		if oldestKey == "" || rec.seenAt.Before(oldestAt) {
			oldestKey = key
			oldestAt = rec.seenAt
		}
	}
	if oldestKey != "" {
		delete(e.fingerprints, oldestKey)
	}
}

func (e *Evaluator) entryCounts() (int, int) {
	e.mu.Lock()
	defer e.mu.Unlock()
	return len(e.ipHits), len(e.fingerprints)
}

func (e *Evaluator) fingerprintKeys() []string {
	e.mu.Lock()
	defer e.mu.Unlock()
	keys := make([]string, 0, len(e.fingerprints))
	for key := range e.fingerprints {
		keys = append(keys, key)
	}
	return keys
}

type ipState int

const (
	ipOK ipState = iota
	ipMissing
	ipInvalid
)

func normalizeIP(raw string) (string, ipState) {
	trimmed := strings.TrimSpace(raw)
	if trimmed == "" {
		return "", ipMissing
	}
	addr, err := netip.ParseAddr(trimmed)
	if err != nil {
		return "", ipInvalid
	}
	return addr.Unmap().String(), ipOK
}

func canonicalFingerprint(req EvaluationRequest) string {
	return strings.Join([]string{
		strings.TrimSpace(req.MerchantID),
		strings.ToLower(strings.TrimSpace(req.CustomerEmail)),
		strconv.FormatInt(req.AmountMinor, 10),
		strings.ToUpper(strings.TrimSpace(req.Currency)),
	}, "|")
}

func fingerprintKey(secret []byte, canonical string) string {
	mac := hmac.New(sha256.New, secret)
	_, _ = mac.Write([]byte(canonical))
	return hex.EncodeToString(mac.Sum(nil))
}

func pruneTimes(times []time.Time, cutoff time.Time) []time.Time {
	out := times[:0]
	for _, t := range times {
		if t.After(cutoff) {
			out = append(out, t)
		}
	}
	return out
}
