package infrastructure

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"os"
	"time"

	"github.com/payflow/payment-orchestrator/internal/application"
	"github.com/payflow/payment-orchestrator/internal/domain"
	"github.com/payflow/payment-orchestrator/internal/providers"
	"github.com/payflow/payment-orchestrator/internal/resilience"
	"github.com/payflow/payment-orchestrator/internal/routing"
	"github.com/payflow/payment-orchestrator/internal/security"
)

// callerLaravelCore is the only internal service allowed to start payments,
// run status inquiries, or read provider state.
const callerLaravelCore = "laravel-core"

type HealthResponse struct {
	Service   string `json:"service"`
	Status    string `json:"status"`
	Timestamp string `json:"timestamp"`
}

func NewDefaultOrchestrator() *application.Orchestrator {
	breakers := resilience.NewCircuitBreakerRegistryWithConfig(resilience.LoadConfig(os.Getenv))
	router := routing.NewRouter(
		breakers,
		providers.NewSimulatedGateway("razorpay_sim", []string{"UPI", "CARD", "NETBANKING", "WALLET"}, 15*time.Millisecond),
		providers.NewSimulatedGateway("stripe_sim", []string{"CARD", "WALLET"}, 15*time.Millisecond),
		providers.NewSimulatedGateway("payu_sim", []string{"UPI", "CARD", "NETBANKING"}, 20*time.Millisecond),
	)
	return application.NewOrchestrator(router, breakers, 2*time.Second)
}

// NewHTTPHandler builds the router with the default simulated orchestrator.
func NewHTTPHandler(cfg security.HTTPConfig) http.Handler {
	return NewHTTPHandlerWithOrchestrator(NewDefaultOrchestrator(), cfg)
}

// NewHTTPHandlerWithOrchestrator builds the router. Without a configured
// verifier every sensitive route rejects requests (fail closed).
func NewHTTPHandlerWithOrchestrator(orch *application.Orchestrator, cfg security.HTTPConfig) http.Handler {
	verifier := cfg.Verifier
	if verifier == nil {
		verifier = security.NewVerifier(nil, security.DefaultMaxSkew)
	}
	requireCore := verifier.Require(callerLaravelCore)

	mux := http.NewServeMux()

	mux.HandleFunc("GET /health", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, HealthResponse{
			Service:   "payment-orchestrator",
			Status:    "ok",
			Timestamp: time.Now().UTC().Format(time.RFC3339),
		})
	})

	mux.Handle("GET /v1/providers/status", requireCore(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, map[string]any{
			"service":   "payment-orchestrator",
			"providers": orch.ProviderStates(),
		})
	})))

	mux.Handle("GET /v1/providers/routing", requireCore(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, map[string]any{
			"service": "payment-orchestrator",
			"routes":  orch.RoutingPlan(),
		})
	})))

	mux.Handle("GET /metrics", security.RequireMetrics(cfg.MetricsToken, http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/plain; version=0.0.4")
		_, _ = fmt.Fprintln(w, "# HELP payflow_orchestrator_up Service health indicator.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_orchestrator_up gauge")
		_, _ = fmt.Fprintln(w, "payflow_orchestrator_up 1")
		_, _ = fmt.Fprintln(w, "# HELP payflow_orchestrator_circuit_open Circuit breaker open state (1=OPEN, 0=CLOSED/HALF_OPEN).")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_orchestrator_circuit_open gauge")
		for provider, state := range orch.ProviderStates() {
			openVal := 0
			if state == resilience.StateOpen {
				openVal = 1
			}
			_, _ = fmt.Fprintf(w, "payflow_orchestrator_circuit_open{provider=%q} %d\n", provider, openVal)
		}
	})))

	mux.Handle("POST /v1/payments/process", requireCore(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var req domain.PaymentRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]string{
				"code":    "INVALID_PAYLOAD",
				"message": "Invalid JSON payment request.",
			})
			return
		}
		if req.ID == "" || req.AmountMinor <= 0 || req.Currency == "" {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "VALIDATION_ERROR",
				"message": "id, positive amount_minor, and currency are required.",
			})
			return
		}
		if req.RequestID == "" {
			req.RequestID = r.Header.Get("X-Request-ID")
		}

		res, err := orch.Process(r.Context(), req)
		if err != nil {
			status := http.StatusBadGateway
			if errors.Is(err, routing.ErrNoProviderAvailable) {
				status = http.StatusServiceUnavailable
			}
			writeJSON(w, status, map[string]string{
				"code":    "ORCHESTRATION_FAILED",
				"message": "Payment orchestration failed.",
			})
			return
		}

		writeJSON(w, http.StatusOK, res)
	})))

	mux.Handle("POST /v1/payments/inquire", requireCore(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var req domain.InquiryRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]string{
				"code":    "INVALID_PAYLOAD",
				"message": "Invalid JSON inquiry request.",
			})
			return
		}
		if req.Provider == "" || req.ProviderReference == "" {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "VALIDATION_ERROR",
				"message": "provider and provider_reference are required.",
			})
			return
		}

		res, err := orch.Inquire(r.Context(), req)
		if err != nil {
			status := http.StatusBadGateway
			if errors.Is(err, providers.ErrProviderReferenceNotFound) {
				status = http.StatusNotFound
			}
			writeJSON(w, status, map[string]string{
				"code":    "INQUIRY_FAILED",
				"message": "Payment status inquiry failed.",
			})
			return
		}

		writeJSON(w, http.StatusOK, res)
	})))

	return security.CORS(cfg.AllowedOrigins)(mux)
}

func writeJSON(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}
