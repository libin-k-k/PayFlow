package domain

import "time"

type PaymentStatus string

const (
	PaymentStatusAuthorized PaymentStatus = "AUTHORIZED"
	PaymentStatusCaptured   PaymentStatus = "CAPTURED"
	PaymentStatusFailed     PaymentStatus = "FAILED"
	PaymentStatusUnknown    PaymentStatus = "UNKNOWN"
	PaymentStatusPending    PaymentStatus = "PENDING"
)

type PaymentRequest struct {
	ID                string `json:"id"`
	MerchantID        string `json:"merchant_id"`
	OrderID           string `json:"order_id"`
	AmountMinor       int64  `json:"amount_minor"`
	Currency          string `json:"currency"`
	PaymentMethod     string `json:"payment_method"`
	PreferredProvider string `json:"preferred_provider,omitempty"`
	SimulateOutcome   string `json:"simulate_outcome,omitempty"`
	IdempotencyKey    string `json:"idempotency_key"`
	RequestID         string `json:"request_id,omitempty"`
	CorrelationID     string `json:"correlation_id,omitempty"`
}

type PaymentResult struct {
	PaymentID         string        `json:"payment_id"`
	Provider          string        `json:"provider"`
	ProviderReference string        `json:"provider_reference"`
	Status            PaymentStatus `json:"status"`
	Message           string        `json:"message,omitempty"`
	ProcessedAt       time.Time     `json:"processed_at"`
}

type InquiryRequest struct {
	PaymentID         string `json:"payment_id"`
	Provider          string `json:"provider"`
	ProviderReference string `json:"provider_reference"`
	RequestID         string `json:"request_id,omitempty"`
	CorrelationID     string `json:"correlation_id,omitempty"`
}
