package providers

import (
	"context"

	"github.com/payflow/payment-orchestrator/internal/domain"
)

type Gateway interface {
	Name() string
	SupportedMethods() []string
	Authorize(ctx context.Context, req domain.PaymentRequest) (domain.PaymentResult, error)
	Inquire(ctx context.Context, req domain.InquiryRequest) (domain.PaymentResult, error)
}
