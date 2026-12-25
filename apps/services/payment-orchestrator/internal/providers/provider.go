package providers

import (
	"context"

	"github.com/payflow/payment-orchestrator/internal/domain"
)

type Gateway interface {
	Name() string
	Authorize(ctx context.Context, req domain.PaymentRequest) (domain.PaymentResult, error)
}
