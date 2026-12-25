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

// callerLaravelCore is the only internal service allowed to register endpoints,
// dispatch webhooks, read the DLQ, or replay events.
const callerLaravelCore = "laravel-core"

type HealthResponse struct {
	Service   string `json:"service"`
	Status    string `json:"status"`
	Timestamp string `json:"timestamp"`
}

type endpointRegistration struct {
	MerchantID string `json:"merchant_id"`
	URL        string `json:"url"`
	Secret     string `json:"secret"`
	Status     string `json:"status"`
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

	mux.Handle("PUT /v1/webhooks/endpoints/{endpoint_id}", requireCore(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		endpointID := r.PathValue("endpoint_id")
		var body endpointRegistration
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]string{
				"code":    "INVALID_PAYLOAD",
				"message": "Invalid JSON webhook endpoint registration.",
			})
			return
		}
		if endpointID == "" || body.MerchantID == "" || body.URL == "" || body.Secret == "" {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "VALIDATION_ERROR",
				"message": "endpoint_id, merchant_id, url, and secret are required.",
			})
			return
		}
		if err := engine.RegisterEndpoint(delivery.Endpoint{
			ID:         endpointID,
			MerchantID: body.MerchantID,
			URL:        body.URL,
			Secret:     body.Secret,
			Status:     body.Status,
		}); err != nil {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "TARGET_URL_NOT_ALLOWED",
				"message": "url must be an HTTPS URL to a public host.",
			})
			return
		}
		writeJSON(w, http.StatusOK, map[string]string{
			"id":          endpointID,
			"merchant_id": body.MerchantID,
			"status":      firstNonEmpty(body.Status, delivery.EndpointActive),
		})
	})))

	mux.Handle("POST /v1/webhooks/dispatch", requireCore(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var event delivery.WebhookEvent
		if err := json.NewDecoder(r.Body).Decode(&event); err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]string{
				"code":    "INVALID_PAYLOAD",
				"message": "Invalid JSON webhook dispatch request.",
			})
			return
		}
		if event.TargetURL != "" || event.Secret != "" {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "ARBITRARY_TARGET_REJECTED",
				"message": "Dispatch must use a registered endpoint_id. Do not send target_url or secret.",
			})
			return
		}
		if event.EventID == "" || event.MerchantID == "" || event.EndpointID == "" {
			writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
				"code":    "VALIDATION_ERROR",
				"message": "event_id, merchant_id, and endpoint_id are required.",
			})
			return
		}
		if event.RequestID == "" {
			event.RequestID = r.Header.Get("X-Request-ID")
		}

		res, err := engine.AcceptRegistered(event)
		if err != nil {
			switch {
			case errors.Is(err, delivery.ErrArbitraryTarget):
				writeJSON(w, http.StatusUnprocessableEntity, map[string]string{
					"code":    "ARBITRARY_TARGET_REJECTED",
					"message": "Dispatch must use a registered endpoint_id. Do not send target_url or secret.",
				})
			case errors.Is(err, delivery.ErrEndpointNotFound):
				writeJSON(w, http.StatusNotFound, map[string]string{
					"code":    "ENDPOINT_NOT_FOUND",
					"message": "Registered webhook endpoint was not found.",
				})
			case errors.Is(err, delivery.ErrEndpointForbidden):
				writeJSON(w, http.StatusForbidden, map[string]string{
					"code":    "ENDPOINT_FORBIDDEN",
					"message": "Webhook endpoint does not belong to this merchant.",
				})
			default:
				writeJSON(w, http.StatusInternalServerError, map[string]string{
					"code":    "DISPATCH_FAILED",
					"message": "Webhook dispatch could not be accepted.",
				})
			}
			return
		}
		writeJSON(w, deliveryStatusCode(res.Status), res)
	})))

	mux.Handle("GET /v1/webhooks/dlq", requireCore(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		writeJSON(w, http.StatusOK, map[string]any{
			"items": engine.ListDLQ(),
		})
	})))

	mux.Handle("GET /metrics", security.RequireMetrics(cfg.MetricsToken, http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/plain; version=0.0.4")
		_, _ = fmt.Fprintln(w, "# HELP payflow_webhook_engine_up Service health indicator.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_webhook_engine_up gauge")
		_, _ = fmt.Fprintln(w, "payflow_webhook_engine_up 1")
		_, _ = fmt.Fprintln(w, "# HELP payflow_webhook_dlq_size Current dead-letter queue size.")
		_, _ = fmt.Fprintln(w, "# TYPE payflow_webhook_dlq_size gauge")
		_, _ = fmt.Fprintf(w, "payflow_webhook_dlq_size %d\n", len(engine.ListDLQ()))
	})))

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

func firstNonEmpty(values ...string) string {
	for _, value := range values {
		if value != "" {
			return value
		}
	}
	return ""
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
