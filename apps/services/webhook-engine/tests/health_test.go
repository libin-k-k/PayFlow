package tests

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/payflow/webhook-engine/internal/delivery"
	"github.com/payflow/webhook-engine/internal/handler"
	"github.com/payflow/webhook-engine/internal/security"
)

func TestHealthEndpoint(t *testing.T) {
	engine := delivery.NewEngine(delivery.EngineConfig{})
	t.Cleanup(func() { _ = engine.Close() })
	h := handler.NewHTTPHandler(engine, security.HTTPConfig{})
	req := httptest.NewRequest(http.MethodGet, "/health", nil)
	rec := httptest.NewRecorder()

	h.ServeHTTP(rec, req)

	if rec.Code != http.StatusOK {
		t.Fatalf("expected status 200, got %d", rec.Code)
	}

	var resp handler.HealthResponse
	if err := json.NewDecoder(rec.Body).Decode(&resp); err != nil {
		t.Fatalf("failed to decode response: %v", err)
	}
	if resp.Service != "webhook-engine" || resp.Status != "ok" {
		t.Fatalf("unexpected health response: %+v", resp)
	}
}
