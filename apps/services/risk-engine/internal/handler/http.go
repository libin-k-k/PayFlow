package handler

import (
	"encoding/json"
	"fmt"
	"net/http"
	"time"

	"github.com/payflow/risk-engine/internal/scoring"
)

type HealthResponse struct {
	Service   string `json:"service"`
	Status    string `json:"status"`
	Timestamp string `json:"timestamp"`
}

func NewHTTPHandler() http.Handler {
	return NewHTTPHandlerWithEvaluator(scoring.NewEvaluator())
}

func NewHTTPHandlerWithEvaluator(evaluator *scoring.Evaluator) http.Handler {
	mux := http.NewServeMux()

	mux.HandleFunc("GET /health", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, HealthResponse{
			Service:   "risk-engine",
			Status:    "ok",
			Timestamp: time.Now().UTC().Format(time.RFC3339),
		})
	})

	mux.HandleFunc("GET /metrics", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/plain; version=0.0.4")
		_, _ = fmt.Fprintln(w, "# HELP payflow_risk_engine_up Service health indicator.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_risk_engine_up gauge")
		_, _ = fmt.Fprintln(w, "payflow_risk_engine_up 1")
	})

	mux.HandleFunc("POST /v1/evaluate", func(w http.ResponseWriter, r *http.Request) {
		var req scoring.EvaluationRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]string{
				"code":    "INVALID_PAYLOAD",
				"message": "Invalid JSON risk evaluation request.",
			})
			return
		}
		if req.MerchantID == "" || req.AmountMinor <= 0 {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "VALIDATION_ERROR",
				"message": "merchant_id and positive amount_minor are required.",
			})
			return
		}
		if req.RequestID == "" {
			req.RequestID = r.Header.Get("X-Request-ID")
		}

		res := evaluator.Evaluate(req)
		writeJSON(w, http.StatusOK, res)
	})

	return withCORS(mux)
}

func withCORS(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Access-Control-Allow-Origin", "*")
		w.Header().Set("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
		w.Header().Set("Access-Control-Allow-Headers", "Content-Type, X-Request-ID, X-Correlation-ID")
		if r.Method == http.MethodOptions {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		next.ServeHTTP(w, r)
	})
}

func writeJSON(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}
