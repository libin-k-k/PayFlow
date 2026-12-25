package tests

import (
	"bytes"
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	"github.com/payflow/payment-orchestrator/internal/application"
	"github.com/payflow/payment-orchestrator/internal/domain"
	"github.com/payflow/payment-orchestrator/internal/infrastructure"
	"github.com/payflow/payment-orchestrator/internal/providers"
	"github.com/payflow/payment-orchestrator/internal/resilience"
	"github.com/payflow/payment-orchestrator/internal/routing"
)

func TestTimeoutReturnsUnknownAndRecoversViaStatusInquiry(t *testing.T) {
	breakers := resilience.NewCircuitBreakerRegistry(3, time.Second)
	gw := providers.NewSimulatedGateway("razorpay_sim", []string{"UPI", "CARD"}, 0)
	router := routing.NewRouter(breakers, gw)
	orch := application.NewOrchestrator(router, breakers, 50*time.Millisecond)

	res, err := orch.Process(context.Background(), domain.PaymentRequest{
		ID:              "pay_timeout_01",
		MerchantID:      "mch_01",
		OrderID:         "ord_01",
		AmountMinor:     15000,
		Currency:        "INR",
		PaymentMethod:   "UPI",
		SimulateOutcome: "timeout",
	})
	if err != nil {
		t.Fatalf("expected nil error on timeout recovery path, got %v", err)
	}
	if res.Status != domain.PaymentStatusUnknown {
		t.Fatalf("expected UNKNOWN on timeout, got %s", res.Status)
	}
	if res.ProviderReference == "" {
		t.Fatalf("expected provider_reference to be populated for status inquiry")
	}

	// Recover authoritative status via status inquiry.
	recovered, err := orch.Inquire(context.Background(), domain.InquiryRequest{
		PaymentID:         "pay_timeout_01",
		Provider:          res.Provider,
		ProviderReference: res.ProviderReference,
	})
	if err != nil {
		t.Fatalf("status inquiry failed: %v", err)
	}
	if recovered.Status != domain.PaymentStatusCaptured {
		t.Fatalf("expected CAPTURED from status inquiry, got %s", recovered.Status)
	}
}

func TestCircuitBreakerOpensAndFailsOverToSecondaryProvider(t *testing.T) {
	breakers := resilience.NewCircuitBreakerRegistry(2, 100*time.Millisecond)
	primary := providers.NewSimulatedGateway("razorpay_sim", []string{"CARD"}, 0)
	secondary := providers.NewSimulatedGateway("stripe_sim", []string{"CARD"}, 0)
	router := routing.NewRouter(breakers, primary, secondary)
	orch := application.NewOrchestrator(router, breakers, 200*time.Millisecond)

	// Trigger 2 failures on primary to open its circuit breaker.
	for i := 0; i < 2; i++ {
		res, err := orch.Process(context.Background(), domain.PaymentRequest{
			ID:              "pay_fail",
			AmountMinor:     10000,
			Currency:        "INR",
			PaymentMethod:   "CARD",
			SimulateOutcome: "fail",
		})
		if err != nil {
			t.Fatalf("unexpected error: %v", err)
		}
		if res.Provider != "razorpay_sim" || res.Status != domain.PaymentStatusFailed {
			t.Fatalf("expected razorpay_sim FAILED, got %s %s", res.Provider, res.Status)
		}
	}

	if breakers.ForProvider("razorpay_sim").State() != resilience.StateOpen {
		t.Fatalf("expected razorpay_sim circuit breaker to be OPEN")
	}

	// Next request automatically fails over to healthy secondary provider.
	res, err := orch.Process(context.Background(), domain.PaymentRequest{
		ID:            "pay_failover_01",
		AmountMinor:   10000,
		Currency:      "INR",
		PaymentMethod: "CARD",
	})
	if err != nil {
		t.Fatalf("failover request failed: %v", err)
	}
	if res.Provider != "stripe_sim" || res.Status != domain.PaymentStatusCaptured {
		t.Fatalf("expected failover to stripe_sim CAPTURED, got %s %s", res.Provider, res.Status)
	}
}

func TestHTTPProcessAndProvidersStatusEndpoints(t *testing.T) {
	handler := infrastructure.NewHTTPHandler()

	body, _ := json.Marshal(domain.PaymentRequest{
		ID:                "pay_http_01",
		MerchantID:        "mch_01",
		OrderID:           "ord_01",
		AmountMinor:       50000,
		Currency:          "INR",
		PaymentMethod:     "CARD",
		PreferredProvider: "stripe_sim",
	})

	req := httptest.NewRequest(http.MethodPost, "/v1/payments/process", bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	rec := httptest.NewRecorder()
	handler.ServeHTTP(rec, req)

	if rec.Code != http.StatusOK {
		t.Fatalf("expected 200, got %d: %s", rec.Code, rec.Body.String())
	}

	var result domain.PaymentResult
	if err := json.Unmarshal(rec.Body.Bytes(), &result); err != nil {
		t.Fatalf("failed to decode response: %v", err)
	}
	if result.Provider != "stripe_sim" || result.Status != domain.PaymentStatusCaptured {
		t.Fatalf("expected stripe_sim CAPTURED, got %s %s", result.Provider, result.Status)
	}

	statusReq := httptest.NewRequest(http.MethodGet, "/v1/providers/status", nil)
	statusRec := httptest.NewRecorder()
	handler.ServeHTTP(statusRec, statusReq)
	if statusRec.Code != http.StatusOK {
		t.Fatalf("expected 200 on /v1/providers/status, got %d", statusRec.Code)
	}
}
