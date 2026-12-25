package handler

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
)

type HealthResponse struct {
	Service   string `json:"service"`
	Status    string `json:"status"`
	Timestamp string `json:"timestamp"`
}

func NewHTTPHandler() http.Handler {
	return NewHTTPHandlerWithEngine(delivery.NewEngine(nil, 3, 100*time.Millisecond))
}

func NewHTTPHandlerWithEngine(engine *delivery.Engine) http.Handler {
	mux := http.NewServeMux()

	mux.HandleFunc("GET /health", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, HealthResponse{
			Service:   "webhook-engine",
			Status:    "ok",
			Timestamp: time.Now().UTC().Format(time.RFC3339),
		})
	})

	mux.HandleFunc("POST /v1/webhooks/dispatch", func(w http.ResponseWriter, r *http.Request) {
		var event delivery.WebhookEvent
		if err := json.NewDecoder(r.Body).Decode(&event); err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]string{
				"code":    "INVALID_PAYLOAD",
				"message": "Invalid JSON webhook dispatch request.",
			})
			return
		}
		if event.EventID == "" || event.TargetURL == "" || event.Secret == "" {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "VALIDATION_ERROR",
				"message": "event_id, target_url, and secret are required.",
			})
			return
		}
		if event.RequestID == "" {
			event.RequestID = r.Header.Get("X-Request-ID")
		}

		res := engine.Dispatch(r.Context(), event)
		status := http.StatusOK
		if res.Status != "DELIVERED" {
			status = http.StatusBadGateway
		}
		writeJSON(w, status, res)
	})

	mux.HandleFunc("GET /v1/webhooks/dlq", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, map[string]any{
			"items": engine.ListDLQ(),
		})
	})

	mux.HandleFunc("GET /metrics", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/plain; version=0.0.4")
		_, _ = fmt.Fprintln(w, "# HELP payflow_webhook_engine_up Service health indicator.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_webhook_engine_up gauge")
		_, _ = fmt.Fprintln(w, "payflow_webhook_engine_up 1")
		_, _ = fmt.Fprintln(w, "# HELP payflow_webhook_dlq_size Current dead-letter queue size.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_webhook_dlq_size gauge")
		_, _ = fmt.Fprintf(w, "payflow_webhook_dlq_size %d\n", len(engine.ListDLQ()))
	})

	mux.HandleFunc("POST /v1/webhooks/dlq/{event_id}/replay", func(w http.ResponseWriter, r *http.Request) {
		eventID := r.PathValue("event_id")
		res, err := engine.ReplayDLQ(r.Context(), eventID)
		if err != nil {
			if errors.Is(err, delivery.ErrDLQEventNotFound) {
				writeJSON(w, http.StatusNotFound, map[string]string{
					"code":    "DLQ_EVENT_NOT_FOUND",
					"message": "Dead-letter event was not found.",
				})
				return
			}
			writeJSON(w, http.StatusInternalServerError, map[string]string{
				"code":    "REPLAY_FAILED",
				"message": err.Error(),
			})
			return
		}

		status := http.StatusOK
		if res.Status != "DELIVERED" {
			status = http.StatusBadGateway
		}
		writeJSON(w, status, res)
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
