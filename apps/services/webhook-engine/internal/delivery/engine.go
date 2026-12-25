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

type WebhookEvent struct {
	EventID       string          `json:"event_id"`
	MerchantID    string          `json:"merchant_id"`
	EventType     string          `json:"event_type"`
	TargetURL     string          `json:"target_url"`
	Secret        string          `json:"secret"`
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
	maxAttempts int
	baseBackoff time.Duration

	mu        sync.Mutex
	delivered map[string]DeliveryResult
	dlq       map[string]DeadLetterEvent
}

func NewEngine(client *http.Client, maxAttempts int, baseBackoff time.Duration) *Engine {
	if client == nil {
		client = &http.Client{Timeout: 5 * time.Second}
	}
	if maxAttempts <= 0 {
		maxAttempts = 3
	}
	if baseBackoff <= 0 {
		baseBackoff = 100 * time.Millisecond
	}
	return &Engine{
		client:      client,
		maxAttempts: maxAttempts,
		baseBackoff: baseBackoff,
		delivered:   make(map[string]DeliveryResult),
		dlq:         make(map[string]DeadLetterEvent),
	}
}

func (e *Engine) Dispatch(ctx context.Context, event WebhookEvent) DeliveryResult {
	e.mu.Lock()
	if prev, ok := e.delivered[event.EventID]; ok {
		e.mu.Unlock()
		prev.Deduplicated = true
		return prev
	}
	e.mu.Unlock()

	return e.deliverWithRetry(ctx, event, false)
}

func (e *Engine) ReplayDLQ(ctx context.Context, eventID string) (DeliveryResult, error) {
	e.mu.Lock()
	entry, ok := e.dlq[eventID]
	if !ok {
		e.mu.Unlock()
		return DeliveryResult{}, ErrDLQEventNotFound
	}
	entry.ReplayCount++
	e.dlq[eventID] = entry
	e.mu.Unlock()

	res := e.deliverWithRetry(ctx, entry.Event, true)
	if res.Status == "DELIVERED" {
		e.mu.Lock()
		delete(e.dlq, eventID)
		e.mu.Unlock()
	}
	return res, nil
}

func (e *Engine) ListDLQ() []DeadLetterEvent {
	e.mu.Lock()
	defer e.mu.Unlock()

	items := make([]DeadLetterEvent, 0, len(e.dlq))
	for _, entry := range e.dlq {
		// Never expose signing secret in DLQ inspection output.
		sanitized := entry
		sanitized.Event.Secret = ""
		items = append(items, sanitized)
	}
	return items
}

func (e *Engine) deliverWithRetry(ctx context.Context, event WebhookEvent, isReplay bool) DeliveryResult {
	started := time.Now()
	body := event.Payload
	if len(body) == 0 {
		body = []byte("{}")
	}

	var lastStatus int
	var lastErr string

	for attempt := 1; attempt <= e.maxAttempts; attempt++ {
		timestamp := strconv.FormatInt(time.Now().UTC().Unix(), 10)
		signature := SignPayload(event.Secret, timestamp, body)

		req, err := http.NewRequestWithContext(ctx, http.MethodPost, event.TargetURL, bytes.NewReader(body))
		if err != nil {
			lastErr = err.Error()
			break
		}
		req.Header.Set("Content-Type", "application/json")
		req.Header.Set("X-PayFlow-Event-ID", event.EventID)
		req.Header.Set("X-PayFlow-Event-Type", event.EventType)
		req.Header.Set("X-PayFlow-Timestamp", timestamp)
		req.Header.Set("X-PayFlow-Signature", signature)

		resp, err := e.client.Do(req)
		if err != nil {
			lastErr = err.Error()
		} else {
			lastStatus = resp.StatusCode
			_ = resp.Body.Close()

			if resp.StatusCode >= 200 && resp.StatusCode < 300 {
				res := DeliveryResult{
					EventID:     event.EventID,
					Status:      "DELIVERED",
					Attempts:    attempt,
					HTTPStatus:  resp.StatusCode,
					CompletedAt: time.Now().UTC(),
				}
				e.mu.Lock()
				e.delivered[event.EventID] = res
				e.mu.Unlock()

				slog.Info("webhook delivered",
					"service", "webhook-engine",
					"operation", "dispatch_webhook",
					"event_id", event.EventID,
					"event_type", event.EventType,
					"request_id", event.RequestID,
					"correlation_id", event.CorrelationID,
					"attempts", attempt,
					"is_replay", isReplay,
					"result", "DELIVERED",
					"duration_ms", time.Since(started).Milliseconds(),
				)
				return res
			}

			lastErr = "merchant endpoint returned status " + strconv.Itoa(resp.StatusCode)

			// Do not retry permanent 4xx configuration errors (except 429 rate limit).
			if resp.StatusCode >= 400 && resp.StatusCode < 500 && resp.StatusCode != http.StatusTooManyRequests {
				return e.routeToDLQ(event, attempt, lastStatus, lastErr, started)
			}
		}

		if attempt < e.maxAttempts {
			backoff := e.backoffWithJitter(attempt)
			select {
			case <-time.After(backoff):
			case <-ctx.Done():
				lastErr = ctx.Err().Error()
				return e.routeToDLQ(event, attempt, lastStatus, lastErr, started)
			}
		}
	}

	return e.routeToDLQ(event, e.maxAttempts, lastStatus, lastErr, started)
}

func (e *Engine) routeToDLQ(event WebhookEvent, attempts int, httpStatus int, lastErr string, started time.Time) DeliveryResult {
	now := time.Now().UTC()

	e.mu.Lock()
	replayCount := 0
	if existing, ok := e.dlq[event.EventID]; ok {
		replayCount = existing.ReplayCount
	}
	e.dlq[event.EventID] = DeadLetterEvent{
		Event:       event,
		Attempts:    attempts,
		HTTPStatus:  httpStatus,
		LastError:   lastErr,
		DeadAt:      now,
		ReplayCount: replayCount,
	}
	e.mu.Unlock()

	slog.Warn("webhook routed to dead-letter queue",
		"service", "webhook-engine",
		"operation", "dispatch_webhook",
		"event_id", event.EventID,
		"event_type", event.EventType,
		"request_id", event.RequestID,
		"correlation_id", event.CorrelationID,
		"attempts", attempts,
		"http_status", httpStatus,
		"result", "DEAD_LETTERED",
		"duration_ms", time.Since(started).Milliseconds(),
	)

	return DeliveryResult{
		EventID:     event.EventID,
		Status:      "DEAD_LETTERED",
		Attempts:    attempts,
		HTTPStatus:  httpStatus,
		LastError:   lastErr,
		CompletedAt: now,
	}
}

func (e *Engine) backoffWithJitter(attempt int) time.Duration {
	delay := e.baseBackoff * (1 << (attempt - 1))
	jitter := time.Duration(rand.Int64N(int64(e.baseBackoff) + 1))
	return delay + jitter
}
