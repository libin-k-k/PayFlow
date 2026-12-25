package tests

import (
	"bytes"
	"net/http"
	"net/http/httptest"
	"strconv"
	"testing"
	"time"

	"github.com/payflow/payment-orchestrator/internal/infrastructure"
	"github.com/payflow/payment-orchestrator/internal/security"
)

const (
	testCoreSecret = "core_test_secret_0123456789abcdef0123"
	testRiskSecret = "risk_test_secret_0123456789abcdef0123"
	testOrigin     = "https://merchant.example.com"
)

func securedTestConfig(t *testing.T) security.HTTPConfig {
	t.Helper()
	secrets, err := security.ParseServiceClients("laravel-core=" + testCoreSecret + ",risk-engine=" + testRiskSecret)
	if err != nil {
		t.Fatalf("failed to parse clients: %v", err)
	}
	return security.HTTPConfig{
		Verifier:       security.NewVerifier(secrets, security.DefaultMaxSkew),
		AllowedOrigins: []string{testOrigin},
		MetricsToken:   "metrics_test_token_0123456789abcdef",
	}
}

// signedRequest signs as laravel-core with a fresh nonce.
func signedRequest(t *testing.T, method, path string, body []byte) *http.Request {
	t.Helper()
	return signedRequestAs(t, "laravel-core", testCoreSecret, method, path, body)
}

func signedRequestAs(t *testing.T, serviceID, secret, method, path string, body []byte) *http.Request {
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

func TestSensitiveRoutesRejectUnauthenticatedCallers(t *testing.T) {
	h := infrastructure.NewHTTPHandler(securedTestConfig(t))
	for _, tc := range []struct{ method, path string }{
		{http.MethodPost, "/v1/payments/process"},
		{http.MethodPost, "/v1/payments/inquire"},
		{http.MethodGet, "/v1/providers/status"},
		{http.MethodGet, "/v1/providers/routing"},
	} {
		rec := httptest.NewRecorder()
		h.ServeHTTP(rec, httptest.NewRequest(tc.method, tc.path, bytes.NewReader([]byte(`{}`))))
		if rec.Code != http.StatusUnauthorized {
			t.Fatalf("%s %s without credentials: expected 401, got %d", tc.method, tc.path, rec.Code)
		}
	}
}

func TestOtherServiceIsForbiddenFromPayments(t *testing.T) {
	h := infrastructure.NewHTTPHandler(securedTestConfig(t))
	req := signedRequestAs(t, "risk-engine", testRiskSecret, http.MethodGet, "/v1/providers/status", nil)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusForbidden {
		t.Fatalf("expected 403 for risk-engine on providers status, got %d", rec.Code)
	}
}

func TestFailClosedWithoutVerifier(t *testing.T) {
	h := infrastructure.NewHTTPHandler(security.HTTPConfig{})
	req := signedRequest(t, http.MethodGet, "/v1/providers/status", nil)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 when no clients are configured, got %d", rec.Code)
	}
}

func TestInvalidSignatureIsUnauthorized(t *testing.T) {
	h := infrastructure.NewHTTPHandler(securedTestConfig(t))
	req := signedRequest(t, http.MethodPost, "/v1/payments/process", []byte(`{"id":"pay_1","amount_minor":1000,"currency":"INR"}`))
	sig := req.Header.Get(security.HeaderServiceSignature)
	req.Header.Set(security.HeaderServiceSignature, "00"+sig[2:])

	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 for invalid signature, got %d", rec.Code)
	}
}

func TestSignedRequestCannotBeReplayed(t *testing.T) {
	h := infrastructure.NewHTTPHandler(securedTestConfig(t))
	req := signedRequest(t, http.MethodGet, "/v1/providers/status", nil)

	first := httptest.NewRecorder()
	h.ServeHTTP(first, req)
	if first.Code != http.StatusOK {
		t.Fatalf("expected 200 on first use, got %d", first.Code)
	}

	second := httptest.NewRecorder()
	h.ServeHTTP(second, req.Clone(req.Context()))
	if second.Code != http.StatusUnauthorized {
		t.Fatalf("expected replay to be rejected, got %d", second.Code)
	}
}

func TestHealthIsPublicAndCORSIsAllowlisted(t *testing.T) {
	h := infrastructure.NewHTTPHandler(securedTestConfig(t))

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

	denied := httptest.NewRecorder()
	req = httptest.NewRequest(http.MethodOptions, "/v1/payments/process", nil)
	req.Header.Set("Origin", "https://evil.example.com")
	h.ServeHTTP(denied, req)
	if denied.Code != http.StatusForbidden || denied.Header().Get("Access-Control-Allow-Origin") != "" {
		t.Fatalf("expected disallowed preflight to be refused, got %d", denied.Code)
	}
}

// Cross-language contract: the Laravel InternalServiceClient must produce the
// same signature for these inputs (see PlatformAdminAccessTest).
const signatureVectorExpected = "7e27162a3dc6c9ad9dcb1084ed509b42a471df4299d32f86d499499962dae903"

func TestSignatureMatchesCrossLanguageVector(t *testing.T) {
	got := security.Sign(
		[]byte(testCoreSecret),
		http.MethodPost,
		"/v1/payments/process?x=1",
		"laravel-core",
		"1767225600",
		"nonce-123",
		[]byte(`{"id":"pay_1"}`),
	)
	if got != signatureVectorExpected {
		t.Fatalf("signature vector mismatch: got %s", got)
	}
}
