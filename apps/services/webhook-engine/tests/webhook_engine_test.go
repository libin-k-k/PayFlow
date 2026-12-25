package tests

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
)

func TestHMACSigningAndDeduplication(t *testing.T) {
	var hits atomic.Int32
	secret := "whsec_test_12345"

	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits.Add(1)
		body, _ := io.ReadAll(r.Body)
		ts := r.Header.Get("X-PayFlow-Timestamp")
		sig := r.Header.Get("X-PayFlow-Signature")
		if !delivery.VerifySignature(secret, ts, body, sig) {
			t.Errorf("invalid HMAC signature received")
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	engine := delivery.NewEngine(target.Client(), 3, 5*time.Millisecond)
	event := delivery.WebhookEvent{
		EventID:    "evt_dedup_001",
		MerchantID: "mch_01",
		EventType:  "payment.captured",
		TargetURL:  target.URL,
		Secret:     secret,
		Payload:    json.RawMessage(`{"payment_id":"pay_01","amount_minor":10050}`),
	}

	first := engine.Dispatch(context.Background(), event)
	if first.Status != "DELIVERED" || first.Deduplicated {
		t.Fatalf("expected DELIVERED on first attempt, got %+v", first)
	}

	// Duplicate delivery of same event_id is deduplicated idempotently.
	second := engine.Dispatch(context.Background(), event)
	if !second.Deduplicated || hits.Load() != 1 {
		t.Fatalf("expected deduplicated replay with 1 HTTP hit, got dedup=%v hits=%d", second.Deduplicated, hits.Load())
	}
}

func TestTransientFailureRetriesAndRecovers(t *testing.T) {
	var hits atomic.Int32

	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		if hits.Add(1) < 3 {
			w.WriteHeader(http.StatusServiceUnavailable)
			return
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	engine := delivery.NewEngine(target.Client(), 3, 5*time.Millisecond)
	res := engine.Dispatch(context.Background(), delivery.WebhookEvent{
		EventID:   "evt_retry_001",
		EventType: "payment.captured",
		TargetURL: target.URL,
		Secret:    "whsec_retry",
		Payload:   json.RawMessage(`{"ok":true}`),
	})

	if res.Status != "DELIVERED" || res.Attempts != 3 {
		t.Fatalf("expected DELIVERED on attempt 3, got %+v", res)
	}
}

func TestPermanent4xxRoutesToDLQAndReplaySucceeds(t *testing.T) {
	var shouldSucceed atomic.Bool

	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		if !shouldSucceed.Load() {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	engine := delivery.NewEngine(target.Client(), 3, 5*time.Millisecond)
	res := engine.Dispatch(context.Background(), delivery.WebhookEvent{
		EventID:   "evt_dlq_001",
		EventType: "refund.succeeded",
		TargetURL: target.URL,
		Secret:    "whsec_dlq",
		Payload:   json.RawMessage(`{"refund_id":"rfd_01"}`),
	})

	// Permanent 400 must not retry 3 times; it routes to DLQ after 1 attempt.
	if res.Status != "DEAD_LETTERED" || res.Attempts != 1 {
		t.Fatalf("expected immediate DEAD_LETTERED after 1 attempt, got %+v", res)
	}

	dlqItems := engine.ListDLQ()
	if len(dlqItems) != 1 || dlqItems[0].Event.Secret != "" {
		t.Fatalf("expected 1 sanitized DLQ item, got %+v", dlqItems)
	}

	// Target recovers; replay succeeds and clears DLQ.
	shouldSucceed.Store(true)
	replayed, err := engine.ReplayDLQ(context.Background(), "evt_dlq_001")
	if err != nil || replayed.Status != "DELIVERED" {
		t.Fatalf("expected DLQ replay DELIVERED, got err=%v res=%+v", err, replayed)
	}
	if len(engine.ListDLQ()) != 0 {
		t.Fatalf("expected empty DLQ after successful replay")
	}
}
