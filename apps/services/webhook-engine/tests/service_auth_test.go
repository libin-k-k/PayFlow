package tests

import (
	"bytes"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
	"github.com/payflow/webhook-engine/internal/handler"
	"github.com/payflow/webhook-engine/internal/security"
)

const (
	testCoreSecret   = "core_test_secret_0123456789abcdef0123"
	testRiskSecret   = "risk_test_secret_0123456789abcdef0123"
	testOrigin       = "https://merchant.example.com"
	testMetricsToken = "metrics_test_token_0123456789abcdef"
)

func newSecuredHandler(t *testing.T) http.Handler {
	t.Helper()
	secrets, err := security.ParseServiceClients("laravel-core=" + testCoreSecret + ",risk-engine=" + testRiskSecret)
	if err != nil {
		t.Fatalf("failed to parse clients: %v", err)
	}
	engine := delivery.NewEngine(delivery.EngineConfig{})
	t.Cleanup(func() { _ = engine.Close() })
	return handler.NewHTTPHandler(engine, security.HTTPConfig{
		Verifier:       security.NewVerifier(secrets, security.DefaultMaxSkew),
		AllowedOrigins: []string{testOrigin},
		MetricsToken:   testMetricsToken,
	})
}

func signedRequest(t *testing.T, method, path, serviceID, secret string, body []byte) *http.Request {
	t.Helper()
	req := httptest.NewRequest(method, path, bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	ts := strconv.FormatInt(time.Now().Unix(), 10)
	nonce := strconv.FormatInt(time.Now().UnixNano(), 10)
	req.Header.Set(security.HeaderServiceID, serviceID)
	req.Header.Set(security.HeaderServiceTimestamp, ts)
	req.Header.Set(security.HeaderServiceNonce, nonce)
	req.Header.Set(security.HeaderServiceSignature,
		security.Sign([]byte(secret), method, req.URL.RequestURI(), serviceID, ts, nonce, body))
	return req
}

func TestSensitiveRoutesRequireAuthentication(t *testing.T) {
	h := newSecuredHandler(t)

	cases := []struct {
		method, path string
		body         []byte
	}{
		{http.MethodGet, "/v1/webhooks/dlq", nil},
		{http.MethodPost, "/v1/webhooks/dispatch", []byte(`{"event_id":"e1"}`)},
		{http.MethodPut, "/v1/webhooks/endpoints/mwe_1", []byte(`{"merchant_id":"mch_01"}`)},
		{http.MethodPost, "/v1/webhooks/dlq/e1/replay", nil},
	}
	for _, tc := range cases {
		rec := httptest.NewRecorder()
		h.ServeHTTP(rec, httptest.NewRequest(tc.method, tc.path, bytes.NewReader(tc.body)))
		if rec.Code != http.StatusUnauthorized {
			t.Fatalf("%s %s without credentials: expected 401, got %d", tc.method, tc.path, rec.Code)
		}
	}
}

func TestHealthStaysPublicAndMetricsRequireToken(t *testing.T) {
	h := newSecuredHandler(t)
	health := httptest.NewRecorder()
	h.ServeHTTP(health, httptest.NewRequest(http.MethodGet, "/health", nil))
	if health.Code != http.StatusOK {
		t.Fatalf("/health: expected 200, got %d", health.Code)
	}

	denied := httptest.NewRecorder()
	h.ServeHTTP(denied, httptest.NewRequest(http.MethodGet, "/metrics", nil))
	if denied.Code != http.StatusUnauthorized {
		t.Fatalf("/metrics without token: expected 401, got %d", denied.Code)
	}

	allowed := httptest.NewRecorder()
	req := httptest.NewRequest(http.MethodGet, "/metrics", nil)
	req.Header.Set("Authorization", "Bearer "+testMetricsToken)
	h.ServeHTTP(allowed, req)
	if allowed.Code != http.StatusOK {
		t.Fatalf("/metrics with token: expected 200, got %d", allowed.Code)
	}
}

func TestWrongSecretIsUnauthorized(t *testing.T) {
	h := newSecuredHandler(t)
	req := signedRequest(t, http.MethodGet, "/v1/webhooks/dlq", "laravel-core", "not_the_real_secret_0123456789abcdef", nil)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 for bad signature, got %d", rec.Code)
	}
}

func TestUnknownServiceIsUnauthorized(t *testing.T) {
	h := newSecuredHandler(t)
	req := signedRequest(t, http.MethodGet, "/v1/webhooks/dlq", "mallory", testCoreSecret, nil)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 for unknown service, got %d", rec.Code)
	}
}

func TestAuthenticatedButUnauthorizedServiceIsForbidden(t *testing.T) {
	h := newSecuredHandler(t)
	req := signedRequest(t, http.MethodGet, "/v1/webhooks/dlq", "risk-engine", testRiskSecret, nil)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusForbidden {
		t.Fatalf("expected 403 for risk-engine on DLQ, got %d", rec.Code)
	}
}

func TestValidSignedRequestSucceedsAndReplayIsRejected(t *testing.T) {
	h := newSecuredHandler(t)
	req := signedRequest(t, http.MethodGet, "/v1/webhooks/dlq", "laravel-core", testCoreSecret, nil)

	first := httptest.NewRecorder()
	h.ServeHTTP(first, req)
	if first.Code != http.StatusOK {
		t.Fatalf("expected 200 for valid signed request, got %d", first.Code)
	}

	// Same headers again: the nonce was already consumed.
	replay := httptest.NewRecorder()
	h.ServeHTTP(replay, req.Clone(req.Context()))
	if replay.Code != http.StatusUnauthorized {
		t.Fatalf("expected replayed request to be rejected with 401, got %d", replay.Code)
	}
}

func TestStaleTimestampIsRejected(t *testing.T) {
	h := newSecuredHandler(t)
	req := httptest.NewRequest(http.MethodGet, "/v1/webhooks/dlq", nil)
	ts := strconv.FormatInt(time.Now().Add(-time.Hour).Unix(), 10)
	nonce := "stale-nonce-0001"
	req.Header.Set(security.HeaderServiceID, "laravel-core")
	req.Header.Set(security.HeaderServiceTimestamp, ts)
	req.Header.Set(security.HeaderServiceNonce, nonce)
	req.Header.Set(security.HeaderServiceSignature,
		security.Sign([]byte(testCoreSecret), http.MethodGet, req.URL.RequestURI(), "laravel-core", ts, nonce, nil))

	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 for stale timestamp, got %d", rec.Code)
	}
}

func TestTamperedBodyIsRejected(t *testing.T) {
	h := newSecuredHandler(t)
	signedBody := []byte(`{"event_id":"evt_a","merchant_id":"mch_01","endpoint_id":"mwe_01"}`)
	req := signedRequest(t, http.MethodPost, "/v1/webhooks/dispatch", "laravel-core", testCoreSecret, signedBody)
	req.Body = httptest.NewRequest(http.MethodPost, "/", strings.NewReader(`{"event_id":"evt_a","merchant_id":"mch_01","endpoint_id":"mwe_evil"}`)).Body

	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 when body differs from signed body, got %d", rec.Code)
	}
}

func TestOversizedBodyIsRejected(t *testing.T) {
	h := newSecuredHandler(t)
	body := bytes.Repeat([]byte("a"), security.MaxRequestBodyBytes+1)
	req := signedRequest(t, http.MethodPost, "/v1/webhooks/dispatch", "laravel-core", testCoreSecret, body)

	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusRequestEntityTooLarge {
		t.Fatalf("expected 413 for oversized body, got %d", rec.Code)
	}
}

func TestDispatchRejectsUnsafeTargetWithGenericMessage(t *testing.T) {
	h := newSecuredHandler(t)
	body, _ := json.Marshal(map[string]string{
		"merchant_id": "mch_01",
		"url":         "http://169.254.169.254/latest/meta-data/",
		"secret":      "whsec_long_enough_for_test_value_123",
	})
	req := signedRequest(t, http.MethodPut, "/v1/webhooks/endpoints/mwe_ssrf", "laravel-core", testCoreSecret, body)

	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnprocessableEntity {
		t.Fatalf("expected 422 for metadata target, got %d", rec.Code)
	}
	if strings.Contains(rec.Body.String(), "169.254") {
		t.Fatalf("error response must not echo the blocked address: %s", rec.Body.String())
	}
}

func TestDispatchRejectsCallerSuppliedTargetAndSecret(t *testing.T) {
	h := newSecuredHandler(t)
	body, _ := json.Marshal(map[string]string{
		"event_id":    "evt_arbitrary",
		"merchant_id": "mch_01",
		"endpoint_id": "mwe_01",
		"target_url":  "https://evil.example.com/hook",
		"secret":      "whsec_attacker",
	})
	req := signedRequest(t, http.MethodPost, "/v1/webhooks/dispatch", "laravel-core", testCoreSecret, body)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnprocessableEntity {
		t.Fatalf("expected 422 for caller-supplied target, got %d: %s", rec.Code, rec.Body.String())
	}
	if !strings.Contains(rec.Body.String(), "ARBITRARY_TARGET_REJECTED") {
		t.Fatalf("expected ARBITRARY_TARGET_REJECTED, got %s", rec.Body.String())
	}
}

func TestCORSAllowlist(t *testing.T) {
	h := newSecuredHandler(t)

	allowed := httptest.NewRecorder()
	req := httptest.NewRequest(http.MethodGet, "/health", nil)
	req.Header.Set("Origin", testOrigin)
	h.ServeHTTP(allowed, req)
	if got := allowed.Header().Get("Access-Control-Allow-Origin"); got != testOrigin {
		t.Fatalf("expected allowed origin echoed, got %q", got)
	}

	denied := httptest.NewRecorder()
	req = httptest.NewRequest(http.MethodGet, "/health", nil)
	req.Header.Set("Origin", "https://evil.example.com")
	h.ServeHTTP(denied, req)
	if got := denied.Header().Get("Access-Control-Allow-Origin"); got != "" {
		t.Fatalf("disallowed origin must not be echoed, got %q", got)
	}

	preflight := httptest.NewRecorder()
	req = httptest.NewRequest(http.MethodOptions, "/v1/webhooks/dispatch", nil)
	req.Header.Set("Origin", "https://evil.example.com")
	h.ServeHTTP(preflight, req)
	if preflight.Code != http.StatusForbidden {
		t.Fatalf("expected 403 preflight for disallowed origin, got %d", preflight.Code)
	}
}

func TestConfigFailsClosed(t *testing.T) {
	empty := func(string) string { return "" }
	if _, err := security.LoadHTTPConfig(empty); err == nil {
		t.Fatalf("expected error when INTERNAL_SERVICE_CLIENTS is missing")
	}

	weak := map[string]string{"INTERNAL_SERVICE_CLIENTS": "laravel-core=change-me-to-something-long-enough-1234"}
	if _, err := security.LoadHTTPConfig(func(k string) string { return weak[k] }); err == nil {
		t.Fatalf("expected placeholder secret to be refused")
	}

	short := map[string]string{"INTERNAL_SERVICE_CLIENTS": "laravel-core=short"}
	if _, err := security.LoadHTTPConfig(func(k string) string { return short[k] }); err == nil {
		t.Fatalf("expected short secret to be refused")
	}

	wildcard := map[string]string{
		"INTERNAL_SERVICE_CLIENTS": "laravel-core=" + testCoreSecret,
		"CORS_ALLOWED_ORIGINS":     "*",
		"METRICS_TOKEN":            testMetricsToken,
	}
	if _, err := security.LoadHTTPConfig(func(k string) string { return wildcard[k] }); err == nil {
		t.Fatalf("expected wildcard CORS origin to be refused")
	}

	missingMetrics := map[string]string{
		"INTERNAL_SERVICE_CLIENTS": "laravel-core=" + testCoreSecret,
	}
	if _, err := security.LoadHTTPConfig(func(k string) string { return missingMetrics[k] }); err == nil {
		t.Fatalf("expected missing METRICS_TOKEN to be refused")
	}
}
