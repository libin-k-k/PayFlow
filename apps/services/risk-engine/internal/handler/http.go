package handler

import (
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
	"time"

	"github.com/payflow/risk-engine/internal/scoring"
	"github.com/payflow/risk-engine/internal/security"
)

// callerLaravelCore is the only internal service allowed to request risk evaluations.
const callerLaravelCore = "laravel-core"

type HealthResponse struct {
	Service   string `json:"service"`
	Status    string `json:"status"`
	Timestamp string `json:"timestamp"`
}

// NewHTTPHandler builds the router with a default evaluator and the given security config.
func NewHTTPHandler(cfg security.HTTPConfig) http.Handler {
	return NewHTTPHandlerWithEvaluator(scoring.NewEvaluator(), cfg)
}

// NewHTTPHandlerWithEvaluator builds the router. Without a configured verifier
// every evaluation request is rejected (fail closed).
func NewHTTPHandlerWithEvaluator(evaluator *scoring.Evaluator, cfg security.HTTPConfig) http.Handler {
	verifier := cfg.Verifier
	if verifier == nil {
		verifier = security.NewVerifier(nil, security.DefaultMaxSkew)
	}
	requireCore := verifier.Require(callerLaravelCore)

	mux := http.NewServeMux()

	mux.HandleFunc("GET /health", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, HealthResponse{
			Service:   "risk-engine",
			Status:    "ok",
			Timestamp: time.Now().UTC().Format(time.RFC3339),
		})
	})

	mux.Handle("GET /metrics", security.RequireMetrics(cfg.MetricsToken, http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/plain; version=0.0.4")
		_, _ = fmt.Fprintln(w, "# HELP payflow_risk_engine_up Service health indicator.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_risk_engine_up gauge")
		_, _ = fmt.Fprintln(w, "payflow_risk_engine_up 1")
	})))

	mux.Handle("POST /v1/evaluate", requireCore(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var req scoring.EvaluationRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]string{
				"code":    "INVALID_PAYLOAD",
				"message": "Invalid JSON risk evaluation request.",
			})
			return
		}
		if req.MerchantID == "" || req.AmountMinor <= 0 || len(strings.TrimSpace(req.Currency)) != 3 {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "VALIDATION_ERROR",
				"message": "merchant_id, positive amount_minor, and a 3-letter currency are required.",
			})
			return
		}
		// Client IP comes only from the signed Laravel payload. Proxy headers are
		// ignored so a caller cannot spoof velocity identity with X-Forwarded-For.
		if req.RequestID == "" {
			req.RequestID = r.Header.Get("X-Request-ID")
		}

		res := evaluator.Evaluate(req)
		writeJSON(w, http.StatusOK, res)
	})))

	return security.CORS(cfg.AllowedOrigins)(mux)
}

func writeJSON(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}
