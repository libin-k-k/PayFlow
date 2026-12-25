package tests

import (
	"bytes"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strconv"
	"testing"
	"time"

	"github.com/payflow/risk-engine/internal/handler"
	"github.com/payflow/risk-engine/internal/security"
)

const (
	testCoreSecret = "core_test_secret_0123456789abcdef0123"
	testOrigin     = "https://merchant.example.com"
)

func securedRiskHandler(t *testing.T) http.Handler {
	t.Helper()
	secrets, err := security.ParseServiceClients("laravel-core=" + testCoreSecret)
	if err != nil {
		t.Fatalf("failed to parse clients: %v", err)
	}
	return handler.NewHTTPHandler(security.HTTPConfig{
		Verifier:       security.NewVerifier(secrets, security.DefaultMaxSkew),
		AllowedOrigins: []string{testOrigin},
		MetricsToken:   "metrics_test_token_0123456789abcdef",
	})
}

func signedEvaluateRequest(t *testing.T, serviceID, secret string, body []byte) *http.Request {
	t.Helper()
	req := httptest.NewRequest(http.MethodPost, "/v1/evaluate", bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	ts := strconv.FormatInt(time.Now().Unix(), 10)
	nonce := strconv.FormatInt(time.Now().UnixNano(), 10)
	req.Header.Set(security.HeaderServiceID, serviceID)
	req.Header.Set(security.HeaderServiceTimestamp, ts)
	req.Header.Set(security.HeaderServiceNonce, nonce)
	req.Header.Set(security.HeaderServiceSignature,
		security.Sign([]byte(secret), http.MethodPost, req.URL.RequestURI(), serviceID, ts, nonce, body))
	return req
}

func TestEvaluateRequiresServiceAuthentication(t *testing.T) {
	h := securedRiskHandler(t)
	body := []byte(`{"merchant_id":"mch_01","amount_minor":10000,"currency":"INR","ip_address":"203.0.113.10"}`)

	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, httptest.NewRequest(http.MethodPost, "/v1/evaluate", bytes.NewReader(body)))
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 without credentials, got %d", rec.Code)
	}

	rec = httptest.NewRecorder()
	h.ServeHTTP(rec, signedEvaluateRequest(t, "laravel-core", "wrong_secret_0123456789abcdef012345", body))
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 with wrong secret, got %d", rec.Code)
	}

	rec = httptest.NewRecorder()
	h.ServeHTTP(rec, signedEvaluateRequest(t, "laravel-core", testCoreSecret, body))
	if rec.Code != http.StatusOK {
		t.Fatalf("expected 200 with valid signature, got %d: %s", rec.Code, rec.Body.String())
	}

	var resp map[string]any
	if err := json.Unmarshal(rec.Body.Bytes(), &resp); err != nil {
		t.Fatalf("failed to decode response: %v", err)
	}
	if _, ok := resp["decision"]; !ok {
		t.Fatalf("expected decision in response, got %v", resp)
	}
}

func TestHealthIsPublicAndCORSIsAllowlisted(t *testing.T) {
	h := securedRiskHandler(t)

	rec := httptest.NewRecorder()
	req := httptest.NewRequest(http.MethodGet, "/health", nil)
	req.Header.Set("Origin", testOrigin)
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusOK {
		t.Fatalf("expected public health 200, got %d", rec.Code)
	}
	if got := rec.Header().Get("Access-Control-Allow-Origin"); got != testOrigin {
		t.Fatalf("expected allowlisted origin, got %q", got)
	}

	metricsDenied := httptest.NewRecorder()
	h.ServeHTTP(metricsDenied, httptest.NewRequest(http.MethodGet, "/metrics", nil))
	if metricsDenied.Code != http.StatusUnauthorized {
		t.Fatalf("expected /metrics without token to return 401, got %d", metricsDenied.Code)
	}

	rec = httptest.NewRecorder()
	req = httptest.NewRequest(http.MethodGet, "/health", nil)
	req.Header.Set("Origin", "https://evil.example.com")
	h.ServeHTTP(rec, req)
	if got := rec.Header().Get("Access-Control-Allow-Origin"); got != "" {
		t.Fatalf("disallowed origin must not be echoed, got %q", got)
	}
}
