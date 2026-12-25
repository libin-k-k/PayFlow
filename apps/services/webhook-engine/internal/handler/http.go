package handler

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
	"github.com/payflow/webhook-engine/internal/security"
)

// callerLaravelCore is the only internal service allowed to dispatch webhooks,
// read the DLQ, or replay events.
const callerLaravelCore = "laravel-core"

type HealthResponse struct {
	Service   string `json:"service"`
	Status    string `json:"status"`
	Timestamp string `json:"timestamp"`
}

// NewHTTPHandler builds the webhook-engine router. Without a configured
// verifier every sensitive route rejects requests (fail closed).
func NewHTTPHandler(engine *delivery.Engine, cfg security.HTTPConfig) http.Handler {
	verifier := cfg.Verifier
	if verifier == nil {
		verifier = security.NewVerifier(nil, security.DefaultMaxSkew)
	}
	requireCore := verifier.Require(callerLaravelCore)

	mux := http.NewServeMux()

	mux.HandleFunc("GET /health", func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, HealthResponse{
			Service:   "webhook-engine",
			Status:    "ok",
			Timestamp: time.Now().UTC().Format(time.RFC3339),
		})
	})

	mux.Handle("POST /v1/webhooks/dispatch", requireCore(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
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
		// Do not echo the policy reason: it would help an attacker map internal networks.
		if err := engine.ValidateTarget(event.TargetURL); err != nil {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "TARGET_URL_NOT_ALLOWED",
				"message": "target_url must be an HTTPS URL to a public host.",
			})
			return
		}
		if event.RequestID == "" {
			event.RequestID = r.Header.Get("X-Request-ID")
		}

		res, err := engine.Accept(event)
		if err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]string{
				"code":    "DISPATCH_FAILED",
				"message": "Webhook dispatch could not be accepted.",
			})
			return
		}
		writeJSON(w, deliveryStatusCode(res.Status), res)
	})))

	mux.Handle("GET /v1/webhooks/dlq", requireCore(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, map[string]any{
			"items": engine.ListDLQ(),
		})
	})))

	mux.HandleFunc("GET /metrics", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/plain; version=0.0.4")
		_, _ = fmt.Fprintln(w, "# HELP payflow_webhook_engine_up Service health indicator.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_webhook_engine_up gauge")
		_, _ = fmt.Fprintln(w, "payflow_webhook_engine_up 1")
		_, _ = fmt.Fprintln(w, "# HELP payflow_webhook_dlq_size Current dead-letter queue size.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_webhook_dlq_size gauge")
		_, _ = fmt.Fprintf(w, "payflow_webhook_dlq_size %d\n", len(engine.ListDLQ()))
	})

	mux.Handle("POST /v1/webhooks/dlq/{event_id}/replay", requireCore(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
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
				"message": "Dead-letter replay failed.",
			})
			return
		}

		writeJSON(w, deliveryStatusCode(res.Status), res)
	})))

	return security.CORS(cfg.AllowedOrigins)(mux)
}

func deliveryStatusCode(status string) int {
	switch status {
	case "DELIVERED":
		return http.StatusOK
	case "ACCEPTED":
		return http.StatusAccepted
	case "REJECTED":
		return http.StatusUnprocessableEntity
	default:
		return http.StatusBadGateway
	}
}

func writeJSON(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}
