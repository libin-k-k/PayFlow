package tests

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/payflow/webhook-engine/internal/delivery"
	"github.com/payflow/webhook-engine/internal/handler"
	"github.com/payflow/webhook-engine/internal/security"
)

func TestDispatchUsesRegisteredEndpointAndRejectsCrossMerchant(t *testing.T) {
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	engine := newLocalTestEngine()
	closeEngine(t, engine)
	registerLocalEndpoint(t, engine, "mwe_acme", "mch_acme", target.URL, "whsec_acme_secret_value")

	secrets, err := security.ParseServiceClients("laravel-core=" + testCoreSecret)
	if err != nil {
		t.Fatalf("parse clients: %v", err)
	}
	h := handler.NewHTTPHandler(engine, security.HTTPConfig{
		Verifier: security.NewVerifier(secrets, security.DefaultMaxSkew),
	})

	okBody, _ := json.Marshal(map[string]any{
		"event_id":    "evt_owned_001",
		"merchant_id": "mch_acme",
		"endpoint_id": "mwe_acme",
		"event_type":  "payment.captured",
		"payload":     map[string]any{"ok": true},
	})
	okReq := signedRequest(t, http.MethodPost, "/v1/webhooks/dispatch", "laravel-core", testCoreSecret, okBody)
	okRec := httptest.NewRecorder()
	h.ServeHTTP(okRec, okReq)
	if okRec.Code != http.StatusAccepted {
		t.Fatalf("expected 202 for owned endpoint, got %d: %s", okRec.Code, okRec.Body.String())
	}

	crossBody, _ := json.Marshal(map[string]any{
		"event_id":    "evt_cross_001",
		"merchant_id": "mch_nova",
		"endpoint_id": "mwe_acme",
		"event_type":  "payment.captured",
		"payload":     map[string]any{"ok": true},
	})
	crossReq := signedRequest(t, http.MethodPost, "/v1/webhooks/dispatch", "laravel-core", testCoreSecret, crossBody)
	crossRec := httptest.NewRecorder()
	h.ServeHTTP(crossRec, crossReq)
	if crossRec.Code != http.StatusForbidden {
		t.Fatalf("expected 403 for cross-merchant endpoint, got %d: %s", crossRec.Code, crossRec.Body.String())
	}
}

func TestEncryptedStateFileHidesSecretsAndOmitsDLQSecret(t *testing.T) {
	path := filepath.Join(t.TempDir(), "webhook-state.json")
	key := []byte("webhook_state_key_for_tests_0123456789")
	store, err := delivery.OpenEncryptedFileStore(path, key)
	if err != nil {
		t.Fatalf("open store: %v", err)
	}
	if err := store.PutEndpoint(delivery.Endpoint{
		ID:         "mwe_secret",
		MerchantID: "mch_01",
		URL:        "https://hooks.example.com/payflow",
		Secret:     "whsec_plaintext_must_not_appear",
		Status:     delivery.EndpointActive,
	}); err != nil {
		t.Fatalf("put endpoint: %v", err)
	}
	if err := store.Close(); err != nil {
		t.Fatalf("close: %v", err)
	}

	raw, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("read: %v", err)
	}
	if strings.Contains(string(raw), "whsec_plaintext_must_not_appear") {
		t.Fatal("encrypted snapshot must not contain the signing secret")
	}
	info, err := os.Stat(path)
	if err != nil {
		t.Fatalf("stat: %v", err)
	}
	if info.Mode().Perm() != 0o600 {
		t.Fatalf("expected mode 0600, got %o", info.Mode().Perm())
	}

	reopened, err := delivery.OpenEncryptedFileStore(path, key)
	if err != nil {
		t.Fatalf("reopen: %v", err)
	}
	ep, ok, err := reopened.GetEndpoint("mwe_secret")
	if err != nil || !ok || ep.Secret != "whsec_plaintext_must_not_appear" {
		t.Fatalf("restart must recover endpoint secret, ok=%v err=%v", ok, err)
	}
}

func TestEncryptedStateRejectsWrongKey(t *testing.T) {
	path := filepath.Join(t.TempDir(), "webhook-state.json")
	key := []byte("webhook_state_key_for_tests_0123456789")
	store, err := delivery.OpenEncryptedFileStore(path, key)
	if err != nil {
		t.Fatalf("open store: %v", err)
	}
	if err := store.PutEndpoint(delivery.Endpoint{
		ID:         "mwe_wrong_key",
		MerchantID: "mch_01",
		URL:        "https://hooks.example.com/payflow",
		Secret:     "whsec_wrong_key_secret",
		Status:     delivery.EndpointActive,
	}); err != nil {
		t.Fatalf("put endpoint: %v", err)
	}
	if err := store.Close(); err != nil {
		t.Fatalf("close: %v", err)
	}

	_, err = delivery.OpenEncryptedFileStore(path, []byte("webhook_state_key_other_tests_012345"))
	if err == nil {
		t.Fatal("wrong WEBHOOK_STATE_KEY must fail to open the encrypted snapshot")
	}
}

func TestEncryptedStateRotatesWithPreviousKey(t *testing.T) {
	path := filepath.Join(t.TempDir(), "webhook-state.json")
	oldKey := []byte("webhook_state_key_old_tests_01234567")
	newKey := []byte("webhook_state_key_new_tests_01234567")

	store, err := delivery.OpenEncryptedFileStore(path, oldKey)
	if err != nil {
		t.Fatalf("open old store: %v", err)
	}
	if err := store.PutEndpoint(delivery.Endpoint{
		ID:         "mwe_rotate",
		MerchantID: "mch_01",
		URL:        "https://hooks.example.com/payflow",
		Secret:     "whsec_rotate_secret",
		Status:     delivery.EndpointActive,
	}); err != nil {
		t.Fatalf("put endpoint: %v", err)
	}
	if err := store.Close(); err != nil {
		t.Fatalf("close old store: %v", err)
	}

	if _, err := delivery.OpenEncryptedFileStore(path, newKey); err == nil {
		t.Fatal("new key alone must not open a snapshot sealed with the previous key")
	}

	rotated, err := delivery.OpenStoreFromEnv(func(name string) string {
		switch name {
		case "WEBHOOK_STATE_PATH":
			return path
		case "WEBHOOK_STATE_KEY":
			return string(newKey)
		case "WEBHOOK_STATE_KEY_PREVIOUS":
			return string(oldKey)
		default:
			return ""
		}
	})
	if err != nil {
		t.Fatalf("open with previous key: %v", err)
	}
	ep, ok, err := rotated.GetEndpoint("mwe_rotate")
	if err != nil || !ok || ep.Secret != "whsec_rotate_secret" {
		t.Fatalf("rotation must recover the endpoint, ok=%v err=%v", ok, err)
	}
	if err := rotated.PutEndpoint(ep); err != nil {
		t.Fatalf("rewrite with current key: %v", err)
	}
	if err := rotated.Close(); err != nil {
		t.Fatalf("close rotated store: %v", err)
	}

	reopened, err := delivery.OpenEncryptedFileStore(path, newKey)
	if err != nil {
		t.Fatalf("current key must open the rewritten snapshot: %v", err)
	}
	ep, ok, err = reopened.GetEndpoint("mwe_rotate")
	if err != nil || !ok || ep.Secret != "whsec_rotate_secret" {
		t.Fatalf("rewritten snapshot must keep the endpoint, ok=%v err=%v", ok, err)
	}
}
