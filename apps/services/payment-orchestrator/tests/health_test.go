package tests

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/payflow/payment-orchestrator/internal/infrastructure"
	"github.com/payflow/payment-orchestrator/internal/security"
)

func TestHealthEndpoint(t *testing.T) {
	handler := infrastructure.NewHTTPHandler(security.HTTPConfig{})
	req := httptest.NewRequest(http.MethodGet, "/health", nil)
	rec := httptest.NewRecorder()

	handler.ServeHTTP(rec, req)

	if rec.Code != http.StatusOK {
		t.Fatalf("expected status 200, got %d", rec.Code)
	}

	var resp infrastructure.HealthResponse
	if err := json.NewDecoder(rec.Body).Decode(&resp); err != nil {
		t.Fatalf("failed to decode response: %v", err)
	}
	if resp.Service != "payment-orchestrator" || resp.Status != "ok" {
		t.Fatalf("unexpected health response: %+v", resp)
	}
}
