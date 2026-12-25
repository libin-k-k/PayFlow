package application

import (
	"context"
	"errors"
	"log/slog"
	"time"

	"github.com/payflow/payment-orchestrator/internal/domain"
	"github.com/payflow/payment-orchestrator/internal/resilience"
	"github.com/payflow/payment-orchestrator/internal/routing"
)

type Orchestrator struct {
	router          *routing.Router
	breakers        *resilience.CircuitBreakerRegistry
	providerTimeout time.Duration
}

func NewOrchestrator(
	router *routing.Router,
	breakers *resilience.CircuitBreakerRegistry,
	providerTimeout time.Duration,
) *Orchestrator {
	if breakers == nil {
		breakers = resilience.NewCircuitBreakerRegistry(3, 30*time.Second)
	}
	if providerTimeout <= 0 {
		providerTimeout = 2 * time.Second
	}
	return &Orchestrator{
		router:          router,
		breakers:        breakers,
		providerTimeout: providerTimeout,
	}
}

func (o *Orchestrator) Process(ctx context.Context, req domain.PaymentRequest) (domain.PaymentResult, error) {
	started := time.Now()
	gateway, err := o.router.Select(req)
	if err != nil {
		slog.Warn("provider selection failed",
			"service", "payment-orchestrator",
			"operation", "process_payment",
			"request_id", req.RequestID,
			"correlation_id", req.CorrelationID,
			"result", "no_provider",
			"duration_ms", time.Since(started).Milliseconds(),
		)
		return domain.PaymentResult{}, err
	}

	cb := o.breakers.ForProvider(gateway.Name())
	callCtx, cancel := context.WithTimeout(ctx, o.providerTimeout)
	defer cancel()

	var result domain.PaymentResult
	execErr := cb.Execute(callCtx, func(attemptCtx context.Context) error {
		var authErr error
		result, authErr = gateway.Authorize(attemptCtx, req)
		return authErr
	})

	// Critical rule: Timeout != Failure. Return UNKNOWN so caller runs status inquiry.
	if errors.Is(execErr, context.DeadlineExceeded) || errors.Is(callCtx.Err(), context.DeadlineExceeded) {
		result.PaymentID = req.ID
		result.Provider = gateway.Name()
		result.Status = domain.PaymentStatusUnknown
		result.Message = "Provider request timed out; run status inquiry to recover authoritative status."
		result.ProcessedAt = time.Now().UTC()

		slog.Warn("provider timeout returned UNKNOWN",
			"service", "payment-orchestrator",
			"operation", "process_payment",
			"provider", gateway.Name(),
			"request_id", req.RequestID,
			"correlation_id", req.CorrelationID,
			"result", string(result.Status),
			"duration_ms", time.Since(started).Milliseconds(),
		)
		return result, nil
	}

	slog.Info("payment processed",
		"service", "payment-orchestrator",
		"operation", "process_payment",
		"provider", gateway.Name(),
		"request_id", req.RequestID,
		"correlation_id", req.CorrelationID,
		"result", string(result.Status),
		"duration_ms", time.Since(started).Milliseconds(),
	)

	if execErr != nil && result.Status == domain.PaymentStatusFailed {
		return result, nil
	}
	return result, execErr
}

func (o *Orchestrator) Inquire(ctx context.Context, req domain.InquiryRequest) (domain.PaymentResult, error) {
	started := time.Now()
	gateway, err := o.router.ByName(req.Provider)
	if err != nil {
		return domain.PaymentResult{}, err
	}

	callCtx, cancel := context.WithTimeout(ctx, o.providerTimeout)
	defer cancel()

	result, err := gateway.Inquire(callCtx, req)
	slog.Info("provider status inquiry completed",
		"service", "payment-orchestrator",
		"operation", "inquire_payment",
		"provider", gateway.Name(),
		"request_id", req.RequestID,
		"correlation_id", req.CorrelationID,
		"result", string(result.Status),
		"duration_ms", time.Since(started).Milliseconds(),
	)
	return result, err
}

func (o *Orchestrator) ProviderStates() map[string]resilience.CircuitState {
	return o.breakers.States()
}

func (o *Orchestrator) RoutingPlan() []routing.Route {
	return o.router.Plan()
}
