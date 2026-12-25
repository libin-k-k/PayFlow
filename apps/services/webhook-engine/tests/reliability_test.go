package tests

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strconv"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
	"github.com/payflow/webhook-engine/internal/handler"
	"github.com/payflow/webhook-engine/internal/security"
)

func TestConcurrentDispatchDeliversOnce(t *testing.T) {
	var hits atomic.Int32
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		hits.Add(1)
		time.Sleep(30 * time.Millisecond)
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	engine := newLocalTestEngine()
	closeEngine(t, engine)
	event := delivery.WebhookEvent{
		EventID:   "evt_concurrent_001",
		EventType: "payment.captured",
		TargetURL: target.URL,
		Secret:    "whsec_concurrent",
		Payload:   json.RawMessage(`{"ok":true}`),
	}

	const callers = 8
	var wg sync.WaitGroup
	wg.Add(callers)
	for i := 0; i < callers; i++ {
		go func() {
			defer wg.Done()
			res := engine.Dispatch(context.Background(), event)
			if res.Status != "DELIVERED" {
				t.Errorf("expected DELIVERED, got %+v", res)
			}
		}()
	}
	wg.Wait()

	if hits.Load() != 1 {
		t.Fatalf("concurrent duplicates must deliver once, got %d hits", hits.Load())
	}
}

func TestFileStoreSurvivesRestart(t *testing.T) {
	var hits atomic.Int32
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		hits.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	path := filepath.Join(t.TempDir(), "webhook-state.json")
	store, err := delivery.OpenFileStore(path)
	if err != nil {
		t.Fatalf("open store: %v", err)
	}
	engine := delivery.NewEngine(delivery.EngineConfig{
		MaxAttempts: 3,
		BaseBackoff: 5 * time.Millisecond,
		Store:       store,
		Outbound: delivery.OutboundPolicy{
			AllowInsecureHTTP:   true,
			AllowPrivateTargets: true,
		},
	})

	event := delivery.WebhookEvent{
		EventID:   "evt_restart_001",
		EventType: "payment.captured",
		TargetURL: target.URL,
		Secret:    "whsec_restart",
		Payload:   json.RawMessage(`{"ok":true}`),
	}
	first := engine.Dispatch(context.Background(), event)
	if first.Status != "DELIVERED" {
		t.Fatalf("expected DELIVERED, got %+v", first)
	}
	if err := engine.Close(); err != nil {
		t.Fatalf("close: %v", err)
	}

	reopened, err := delivery.OpenFileStore(path)
	if err != nil {
		t.Fatalf("reopen store: %v", err)
	}
	engine2 := delivery.NewEngine(delivery.EngineConfig{
		MaxAttempts: 3,
		BaseBackoff: 5 * time.Millisecond,
		Store:       reopened,
		Outbound: delivery.OutboundPolicy{
			AllowInsecureHTTP:   true,
			AllowPrivateTargets: true,
		},
	})
	closeEngine(t, engine2)

	second := engine2.Dispatch(context.Background(), event)
	if !second.Deduplicated || second.Status != "DELIVERED" {
		t.Fatalf("restart must remember delivered event, got %+v", second)
	}
	if hits.Load() != 1 {
		t.Fatalf("restart must not redeliver, got %d hits", hits.Load())
	}
}

func TestPendingDeliveryRecoversAfterRestart(t *testing.T) {
	var hits atomic.Int32
	release := make(chan struct{})
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		hits.Add(1)
		<-release
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	path := filepath.Join(t.TempDir(), "webhook-state.json")
	store, err := delivery.OpenFileStore(path)
	if err != nil {
		t.Fatalf("open store: %v", err)
	}

	now := time.Now().UTC()
	_, claimed, err := store.Claim(delivery.Record{
		EventID:     "evt_pending_001",
		EventType:   "payment.captured",
		TargetURL:   target.URL,
		EndpointID:  target.URL,
		Secret:      "whsec_pending",
		Payload:     json.RawMessage(`{"ok":true}`),
		Status:      delivery.StatusPending,
		NextRetryAt: now,
		CreatedAt:   now,
		UpdatedAt:   now,
	})
	if err != nil || !claimed {
		t.Fatalf("claim pending event: claimed=%v err=%v", claimed, err)
	}
	if err := store.Close(); err != nil {
		t.Fatalf("close store: %v", err)
	}

	reopened, err := delivery.OpenFileStore(path)
	if err != nil {
		t.Fatalf("reopen: %v", err)
	}
	engine := delivery.NewEngine(delivery.EngineConfig{
		MaxAttempts: 3,
		BaseBackoff: 5 * time.Millisecond,
		Store:       reopened,
		Outbound: delivery.OutboundPolicy{
			AllowInsecureHTTP:   true,
			AllowPrivateTargets: true,
		},
	})
	closeEngine(t, engine)

	deadline := time.Now().Add(2 * time.Second)
	for hits.Load() == 0 {
		if time.Now().After(deadline) {
			t.Fatal("restarted engine did not resume pending delivery")
		}
		time.Sleep(10 * time.Millisecond)
	}
	close(release)

	res := engine.Dispatch(context.Background(), delivery.WebhookEvent{
		EventID:   "evt_pending_001",
		EventType: "payment.captured",
		TargetURL: target.URL,
		Secret:    "whsec_pending",
		Payload:   json.RawMessage(`{"ok":true}`),
	})
	if res.Status != "DELIVERED" {
		t.Fatalf("expected recovered delivery, got %+v", res)
	}
}

func TestHTTPDispatchReturnsAcceptedWithoutWaiting(t *testing.T) {
	started := make(chan struct{})
	release := make(chan struct{})
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		close(started)
		<-release
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	engine := newLocalTestEngine()
	closeEngine(t, engine)
	registerLocalEndpoint(t, engine, "mwe_async", "mch_01", target.URL, "whsec_async")
	secrets, err := security.ParseServiceClients("laravel-core=" + testCoreSecret)
	if err != nil {
		t.Fatalf("parse clients: %v", err)
	}
	h := handler.NewHTTPHandler(engine, security.HTTPConfig{
		Verifier: security.NewVerifier(secrets, security.DefaultMaxSkew),
	})

	body, _ := json.Marshal(delivery.WebhookEvent{
		EventID:    "evt_async_001",
		MerchantID: "mch_01",
		EndpointID: "mwe_async",
		EventType:  "payment.captured",
		Payload:    json.RawMessage(`{"ok":true}`),
	})
	req := signedRequest(t, http.MethodPost, "/v1/webhooks/dispatch", "laravel-core", testCoreSecret, body)
	rec := httptest.NewRecorder()

	done := make(chan struct{})
	go func() {
		h.ServeHTTP(rec, req)
		close(done)
	}()

	select {
	case <-done:
	case <-time.After(500 * time.Millisecond):
		t.Fatal("dispatch API blocked on merchant delivery")
	}
	if rec.Code != http.StatusAccepted {
		t.Fatalf("expected 202, got %d: %s", rec.Code, rec.Body.String())
	}

	select {
	case <-started:
	case <-time.After(2 * time.Second):
		t.Fatal("worker did not start delivery")
	}
	close(release)
}

func TestSignatureReplayWindow(t *testing.T) {
	secret := "whsec_sig"
	body := []byte(`{"ok":true}`)
	now := time.Unix(1_700_000_000, 0).UTC()
	ts := strconv.FormatInt(now.Unix(), 10)
	sig := delivery.SignPayload(secret, ts, body)

	if !delivery.VerifySignatureAt(secret, ts, body, sig, now, delivery.DefaultSignatureMaxSkew) {
		t.Fatal("fresh signature should verify")
	}
	if delivery.VerifySignatureAt(secret, ts, body, sig, now.Add(6*time.Minute), delivery.DefaultSignatureMaxSkew) {
		t.Fatal("expired signature must be rejected")
	}
	if delivery.VerifySignatureAt(secret, ts, []byte(`{"ok":false}`), sig, now, delivery.DefaultSignatureMaxSkew) {
		t.Fatal("modified body must be rejected")
	}
	if delivery.VerifySignatureAt(secret, ts, body, "00"+sig[2:], now, delivery.DefaultSignatureMaxSkew) {
		t.Fatal("modified signature must be rejected")
	}
	if delivery.VerifySignatureAt(secret, "not-a-timestamp", body, sig, now, delivery.DefaultSignatureMaxSkew) {
		t.Fatal("malformed timestamp must be rejected")
	}
}

func TestProductionRequiresStatePath(t *testing.T) {
	_, err := delivery.OpenStoreFromEnv(func(key string) string {
		if key == "APP_ENV" {
			return "production"
		}
		if key == "WEBHOOK_STATE_KEY" {
			return "webhook_state_key_for_tests_0123456789"
		}
		return ""
	})
	if err == nil {
		t.Fatal("production must require WEBHOOK_STATE_PATH")
	}
}

func TestStoreRequiresStateKey(t *testing.T) {
	_, err := delivery.OpenStoreFromEnv(func(string) string { return "" })
	if err == nil {
		t.Fatal("running service must require WEBHOOK_STATE_KEY")
	}
}

func TestStoreRejectsWeakPreviousKey(t *testing.T) {
	_, err := delivery.OpenStoreFromEnv(func(name string) string {
		switch name {
		case "WEBHOOK_STATE_KEY":
			return "webhook_state_key_for_tests_0123456789"
		case "WEBHOOK_STATE_KEY_PREVIOUS":
			return "change-me-run-openssl-rand-hex-32"
		default:
			return ""
		}
	})
	if err == nil {
		t.Fatal("placeholder WEBHOOK_STATE_KEY_PREVIOUS must be refused")
	}
}

func TestAcceptRejectsUnsafeTargetBeforeClaim(t *testing.T) {
	engine := delivery.NewEngine(delivery.EngineConfig{})
	closeEngine(t, engine)
	res, err := engine.Accept(delivery.WebhookEvent{
		EventID:   "evt_reject_001",
		TargetURL: "http://127.0.0.1/hook",
		Secret:    "whsec",
	})
	if err != nil {
		t.Fatalf("accept: %v", err)
	}
	if res.Status != "REJECTED" {
		t.Fatalf("expected REJECTED, got %+v", res)
	}
}
