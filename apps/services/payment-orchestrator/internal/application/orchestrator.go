package application

import (
	"context"

	"github.com/payflow/payment-orchestrator/internal/domain"
	"github.com/payflow/payment-orchestrator/internal/resilience"
	"github.com/payflow/payment-orchestrator/internal/routing"
)

type Orchestrator struct {
	router *routing.Router
	policy resilience.Policy
}

func NewOrchestrator(router *routing.Router, policy resilience.Policy) *Orchestrator {
	if policy == nil {
		policy = resilience.PassThroughPolicy{}
	}
	return &Orchestrator{
		router: router,
		policy: policy,
	}
}

func (o *Orchestrator) Process(ctx context.Context, req domain.PaymentRequest) (domain.PaymentResult, error) {
	gateway, err := o.router.Select(req)
	if err != nil {
		return domain.PaymentResult{}, err
	}

	var result domain.PaymentResult
	err = o.policy.Execute(ctx, func(callCtx context.Context) error {
		var authErr error
		result, authErr = gateway.Authorize(callCtx, req)
		return authErr
	})
	return result, err
}
