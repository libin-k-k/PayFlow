package delivery

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"math/rand/v2"
	"net/http"
	"strconv"
	"sync"
	"time"
)

var ErrDLQEventNotFound = errors.New("dead-letter event not found")

const (
	defaultWorkers    = 4
	defaultLease      = 30 * time.Second
	defaultMaxBackoff = 30 * time.Second
	defaultPollEvery  = 25 * time.Millisecond
	maxPersistedError = 240
)

type WebhookEvent struct {
	EventID       string          `json:"event_id"`
	MerchantID    string          `json:"merchant_id"`
	EndpointID    string          `json:"endpoint_id,omitempty"`
	EventType     string          `json:"event_type"`
	TargetURL     string          `json:"target_url,omitempty"`
	Secret        string          `json:"secret,omitempty"`
	Payload       json.RawMessage `json:"payload"`
	RequestID     string          `json:"request_id,omitempty"`
	CorrelationID string          `json:"correlation_id,omitempty"`
}

type DeliveryResult struct {
	EventID      string    `json:"event_id"`
	Status       string    `json:"status"`
	Attempts     int       `json:"attempts"`
	HTTPStatus   int       `json:"http_status,omitempty"`
	Deduplicated bool      `json:"deduplicated,omitempty"`
	LastError    string    `json:"last_error,omitempty"`
	CompletedAt  time.Time `json:"completed_at"`
}

type DeadLetterEvent struct {
	Event       WebhookEvent `json:"event"`
	Attempts    int          `json:"attempts"`
	HTTPStatus  int          `json:"http_status,omitempty"`
	LastError   string       `json:"last_error"`
	DeadAt      time.Time    `json:"dead_at"`
	ReplayCount int          `json:"replay_count"`
}

type Engine struct {
	client      *http.Client
	outbound    OutboundPolicy
	store       Store
	maxAttempts int
	baseBackoff time.Duration
	maxBackoff  time.Duration
	lease       time.Duration
	workers     int

	wake   chan struct{}
	cancel context.CancelFunc
	wg     sync.WaitGroup
	once   sync.Once
}

// EngineConfig configures delivery retries, workers, and the outbound policy.
// The HTTP client is always built from Outbound so that callers cannot supply a
// client that skips SSRF checks. A nil Store uses process memory.
type EngineConfig struct {
	MaxAttempts int
	BaseBackoff time.Duration
	MaxBackoff  time.Duration
	Workers     int
	Lease       time.Duration
	Outbound    OutboundPolicy
	Store       Store
}

func NewEngine(cfg EngineConfig) *Engine {
	maxAttempts := cfg.MaxAttempts
	if maxAttempts <= 0 {
		maxAttempts = 3
	}
	baseBackoff := cfg.BaseBackoff
	if baseBackoff <= 0 {
		baseBackoff = 100 * time.Millisecond
	}
	maxBackoff := cfg.MaxBackoff
	if maxBackoff <= 0 {
		maxBackoff = defaultMaxBackoff
	}
	workers := cfg.Workers
	if workers <= 0 {
		workers = defaultWorkers
	}
	lease := cfg.Lease
	if lease <= 0 {
		lease = defaultLease
	}
	store := cfg.Store
	if store == nil {
		store = NewMemoryStore()
	}

	ctx, cancel := context.WithCancel(context.Background())
	e := &Engine{
		client:      NewOutboundClient(cfg.Outbound),
		outbound:    cfg.Outbound,
		store:       store,
		maxAttempts: maxAttempts,
		baseBackoff: baseBackoff,
		maxBackoff:  maxBackoff,
		lease:       lease,
		workers:     workers,
		wake:        make(chan struct{}, 1),
		cancel:      cancel,
	}
	e.start(ctx)
	return e
}

func (e *Engine) start(ctx context.Context) {
	for i := 0; i < e.workers; i++ {
		e.wg.Add(1)
		owner := "worker-" + strconv.Itoa(i)
		go e.loop(ctx, owner)
	}
}

// Close stops workers and closes the store. It is safe to call more than once.
func (e *Engine) Close() error {
	var err error
	e.once.Do(func() {
		e.cancel()
		e.wg.Wait()
		err = e.store.Close()
	})
	return err
}

// ValidateTarget reports whether a target URL is allowed by the outbound policy.
func (e *Engine) ValidateTarget(raw string) error {
	return e.outbound.ValidateTargetURL(raw)
}

// RegisterEndpoint stores a merchant-owned destination pushed by Laravel.
// Dispatch later resolves URL and secret from this record.
func (e *Engine) RegisterEndpoint(ep Endpoint) error {
	if ep.ID == "" || ep.MerchantID == "" || ep.URL == "" || ep.Secret == "" {
		return errors.New("endpoint id, merchant_id, url, and secret are required")
	}
	if ep.Status == "" {
		ep.Status = EndpointActive
	}
	if ep.Status != EndpointActive && ep.Status != EndpointDisabled {
		return errors.New("endpoint status must be ACTIVE or DISABLED")
	}
	if err := e.outbound.ValidateTargetURL(ep.URL); err != nil {
		return err
	}
	ep.UpdatedAt = time.Now().UTC()
	return e.store.PutEndpoint(ep)
}

// AcceptRegistered resolves a trusted endpoint, then accepts the event.
// Callers must not supply target_url or secret.
func (e *Engine) AcceptRegistered(event WebhookEvent) (DeliveryResult, error) {
	if event.TargetURL != "" || event.Secret != "" {
		return DeliveryResult{}, ErrArbitraryTarget
	}
	if event.EventID == "" || event.MerchantID == "" || event.EndpointID == "" {
		return DeliveryResult{}, errors.New("event_id, merchant_id, and endpoint_id are required")
	}

	ep, ok, err := e.store.GetEndpoint(event.EndpointID)
	if err != nil {
		return DeliveryResult{}, err
	}
	if !ok || ep.Status != EndpointActive {
		return DeliveryResult{}, ErrEndpointNotFound
	}
	if ep.MerchantID != event.MerchantID {
		return DeliveryResult{}, ErrEndpointForbidden
	}

	event.TargetURL = ep.URL
	event.Secret = ep.Secret
	return e.Accept(event)
}

// Accept validates and durably claims the event, then returns without waiting
// for merchant delivery. Duplicate event IDs do not start a second delivery.
func (e *Engine) Accept(event WebhookEvent) (DeliveryResult, error) {
	if err := e.outbound.ValidateTargetURL(event.TargetURL); err != nil {
		return rejectedResult(event.EventID, err), nil
	}

	now := time.Now().UTC()
	payload := event.Payload
	if len(payload) == 0 {
		payload = json.RawMessage(`{}`)
	}
	endpointID := event.EndpointID
	if endpointID == "" {
		endpointID = event.TargetURL
	}
	rec := Record{
		EventID:       event.EventID,
		MerchantID:    event.MerchantID,
		EndpointID:    endpointID,
		EventType:     event.EventType,
		TargetURL:     event.TargetURL,
		Secret:        event.Secret,
		Payload:       payload,
		RequestID:     event.RequestID,
		CorrelationID: event.CorrelationID,
		Status:        StatusPending,
		NextRetryAt:   now,
		CreatedAt:     now,
		UpdatedAt:     now,
	}

	existing, claimed, err := e.store.Claim(rec)
	if err != nil {
		return DeliveryResult{}, err
	}
	if !claimed {
		res := resultFromRecord(existing)
		res.Deduplicated = true
		if !existing.terminal() {
			res.Status = StatusAccepted
		}
		return res, nil
	}

	e.notify()
	return DeliveryResult{
		EventID:     event.EventID,
		Status:      StatusAccepted,
		CompletedAt: now,
	}, nil
}

// Dispatch accepts the event and waits until delivery reaches a terminal state.
// Tests and operator replay use this path. The HTTP dispatch API uses Accept.
func (e *Engine) Dispatch(ctx context.Context, event WebhookEvent) DeliveryResult {
	res, err := e.Accept(event)
	if err != nil {
		return DeliveryResult{
			EventID:     event.EventID,
			Status:      StatusDeadLettered,
			LastError:   "delivery store unavailable",
			CompletedAt: time.Now().UTC(),
		}
	}
	if res.Status == "REJECTED" || res.Status == StatusDelivered || res.Status == StatusDeadLettered {
		return res
	}
	return e.wait(ctx, event.EventID)
}

func (e *Engine) ReplayDLQ(ctx context.Context, eventID string) (DeliveryResult, error) {
	rec, err := e.store.BeginReplay(eventID, time.Now().UTC())
	if err != nil {
		return DeliveryResult{}, err
	}

	// Re-check the target: the policy may be stricter than when the event was accepted.
	if err := e.outbound.ValidateTargetURL(rec.TargetURL); err != nil {
		now := time.Now().UTC()
		rec.Status = StatusDeadLettered
		rec.LastError = "target_url is not allowed"
		rec.DeadAt = now
		rec.UpdatedAt = now
		rec.CompletedAt = now
		_ = e.store.Save(rec)
		return rejectedResult(eventID, err), nil
	}

	e.notify()
	return e.wait(ctx, eventID), nil
}

func (e *Engine) ListDLQ() []DeadLetterEvent {
	records, err := e.store.ListDLQ()
	if err != nil {
		return nil
	}
	items := make([]DeadLetterEvent, 0, len(records))
	for _, rec := range records {
		items = append(items, DeadLetterEvent{
			Event: WebhookEvent{
				EventID:       rec.EventID,
				MerchantID:    rec.MerchantID,
				EndpointID:    rec.EndpointID,
				EventType:     rec.EventType,
				TargetURL:     rec.TargetURL,
				Payload:       rec.Payload,
				RequestID:     rec.RequestID,
				CorrelationID: rec.CorrelationID,
			},
			Attempts:    rec.Attempts,
			HTTPStatus:  rec.HTTPStatus,
			LastError:   rec.LastError,
			DeadAt:      rec.DeadAt,
			ReplayCount: rec.ReplayCount,
		})
	}
	return items
}

func (e *Engine) loop(ctx context.Context, owner string) {
	defer e.wg.Done()
	ticker := time.NewTicker(defaultPollEvery)
	defer ticker.Stop()

	for {
		if e.deliverNext(ctx, owner) {
			continue
		}
		select {
		case <-ctx.Done():
			return
		case <-e.wake:
		case <-ticker.C:
		}
	}
}

func (e *Engine) deliverNext(ctx context.Context, owner string) bool {
	if ctx.Err() != nil {
		return false
	}
	rec, ok, err := e.store.ClaimDue(time.Now().UTC(), e.lease, owner)
	if err != nil || !ok {
		return false
	}
	e.deliverOnce(ctx, rec)
	return true
}

func (e *Engine) deliverOnce(ctx context.Context, rec Record) {
	started := time.Now()
	attempt := rec.Attempts + 1

	if err := e.outbound.ValidateTargetURL(rec.TargetURL); err != nil {
		e.finishDead(rec, attempt, 0, "target_url is not allowed", started)
		return
	}

	body := rec.Payload
	if len(body) == 0 {
		body = []byte("{}")
	}
	timestamp := strconv.FormatInt(time.Now().UTC().Unix(), 10)
	signature := SignPayload(rec.Secret, timestamp, body)

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, rec.TargetURL, bytes.NewReader(body))
	if err != nil {
		e.finishDead(rec, attempt, 0, "invalid target_url", started)
		return
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-PayFlow-Event-ID", rec.EventID)
	req.Header.Set("X-PayFlow-Event-Type", rec.EventType)
	req.Header.Set("X-PayFlow-Timestamp", timestamp)
	req.Header.Set("X-PayFlow-Signature", signature)

	resp, err := e.client.Do(req)
	if err != nil {
		if errors.Is(err, ErrTargetAddressBlocked) || ctx.Err() != nil {
			reason := "target address is not allowed"
			if ctx.Err() != nil {
				reason = "delivery interrupted"
			}
			if errors.Is(err, ErrTargetAddressBlocked) {
				e.finishDead(rec, attempt, 0, reason, started)
				return
			}
			e.scheduleOrDead(rec, attempt, 0, reason, started)
			return
		}
		e.scheduleOrDead(rec, attempt, 0, "merchant endpoint request failed", started)
		return
	}

	status := resp.StatusCode
	_ = drainAndClose(resp.Body)

	if status >= 200 && status < 300 {
		e.finishDelivered(rec, attempt, status, started)
		return
	}
	if status >= 300 && status < 400 {
		e.finishDead(rec, attempt, status, "redirect responses are not followed", started)
		return
	}
	if status >= 400 && status < 500 && status != http.StatusTooManyRequests {
		e.finishDead(rec, attempt, status, "merchant endpoint returned status "+strconv.Itoa(status), started)
		return
	}
	e.scheduleOrDead(rec, attempt, status, "merchant endpoint returned status "+strconv.Itoa(status), started)
}

func (e *Engine) finishDelivered(rec Record, attempt int, status int, started time.Time) {
	now := time.Now().UTC()
	rec.Status = StatusDelivered
	rec.Attempts = attempt
	rec.HTTPStatus = status
	rec.LastError = ""
	rec.LeaseUntil = time.Time{}
	rec.LeaseOwner = ""
	rec.UpdatedAt = now
	rec.CompletedAt = now
	_ = e.store.Save(rec)

	slog.Info("webhook delivered",
		"service", "webhook-engine",
		"operation", "dispatch_webhook",
		"event_id", rec.EventID,
		"event_type", rec.EventType,
		"request_id", rec.RequestID,
		"correlation_id", rec.CorrelationID,
		"attempts", attempt,
		"result", StatusDelivered,
		"duration_ms", time.Since(started).Milliseconds(),
	)
}

func (e *Engine) scheduleOrDead(rec Record, attempt int, status int, lastErr string, started time.Time) {
	if attempt >= e.maxAttempts {
		e.finishDead(rec, attempt, status, lastErr, started)
		return
	}
	now := time.Now().UTC()
	rec.Status = StatusRetryScheduled
	rec.Attempts = attempt
	rec.HTTPStatus = status
	rec.LastError = clipError(lastErr)
	rec.NextRetryAt = now.Add(e.backoffWithJitter(attempt))
	rec.LeaseUntil = time.Time{}
	rec.LeaseOwner = ""
	rec.UpdatedAt = now
	_ = e.store.Save(rec)
	e.notify()
}

func (e *Engine) finishDead(rec Record, attempt int, status int, lastErr string, started time.Time) {
	now := time.Now().UTC()
	rec.Status = StatusDeadLettered
	rec.Attempts = attempt
	rec.HTTPStatus = status
	rec.LastError = clipError(lastErr)
	rec.LeaseUntil = time.Time{}
	rec.LeaseOwner = ""
	rec.UpdatedAt = now
	rec.CompletedAt = now
	rec.DeadAt = now
	_ = e.store.Save(rec)

	slog.Warn("webhook routed to dead-letter queue",
		"service", "webhook-engine",
		"operation", "dispatch_webhook",
		"event_id", rec.EventID,
		"event_type", rec.EventType,
		"request_id", rec.RequestID,
		"correlation_id", rec.CorrelationID,
		"attempts", attempt,
		"http_status", status,
		"result", StatusDeadLettered,
		"duration_ms", time.Since(started).Milliseconds(),
	)
}

func (e *Engine) wait(ctx context.Context, eventID string) DeliveryResult {
	ticker := time.NewTicker(5 * time.Millisecond)
	defer ticker.Stop()
	for {
		rec, ok, err := e.store.Get(eventID)
		if err != nil {
			return DeliveryResult{EventID: eventID, Status: StatusDeadLettered, LastError: "delivery store unavailable", CompletedAt: time.Now().UTC()}
		}
		if ok && rec.terminal() {
			return resultFromRecord(rec)
		}
		select {
		case <-ctx.Done():
			return DeliveryResult{EventID: eventID, Status: StatusAccepted, LastError: "delivery still in progress", CompletedAt: time.Now().UTC()}
		case <-ticker.C:
		}
	}
}

func (e *Engine) notify() {
	select {
	case e.wake <- struct{}{}:
	default:
	}
}

func (e *Engine) backoffWithJitter(attempt int) time.Duration {
	delay := e.baseBackoff * (1 << (attempt - 1))
	if delay > e.maxBackoff {
		delay = e.maxBackoff
	}
	jitter := time.Duration(rand.Int64N(int64(e.baseBackoff) + 1))
	return delay + jitter
}

func resultFromRecord(rec Record) DeliveryResult {
	status := rec.Status
	if status == StatusPending || status == StatusInFlight || status == StatusRetryScheduled {
		status = StatusAccepted
	}
	completed := rec.CompletedAt
	if completed.IsZero() {
		completed = rec.UpdatedAt
	}
	return DeliveryResult{
		EventID:     rec.EventID,
		Status:      status,
		Attempts:    rec.Attempts,
		HTTPStatus:  rec.HTTPStatus,
		LastError:   rec.LastError,
		CompletedAt: completed,
	}
}

func clipError(msg string) string {
	if len(msg) <= maxPersistedError {
		return msg
	}
	return msg[:maxPersistedError]
}
