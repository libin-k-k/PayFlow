package providers

import (
	"context"
	"errors"
	"fmt"
	"strings"
	"sync"
	"time"

	"github.com/payflow/payment-orchestrator/internal/domain"
)

var ErrProviderReferenceNotFound = errors.New("provider reference not found")

type SimulatedGateway struct {
	name             string
	supportedMethods []string
	latency          time.Duration

	mu      sync.RWMutex
	records map[string]domain.PaymentResult
}

func NewSimulatedGateway(name string, methods []string, latency time.Duration) *SimulatedGateway {
	normalized := make([]string, 0, len(methods))
	for _, m := range methods {
		normalized = append(normalized, strings.ToUpper(strings.TrimSpace(m)))
	}
	return &SimulatedGateway{
		name:             name,
		supportedMethods: normalized,
		latency:          latency,
		records:          make(map[string]domain.PaymentResult),
	}
}

func (g *SimulatedGateway) Name() string {
	return g.name
}

func (g *SimulatedGateway) SupportedMethods() []string {
	return g.supportedMethods
}

func (g *SimulatedGateway) Authorize(ctx context.Context, req domain.PaymentRequest) (domain.PaymentResult, error) {
	providerRef := fmt.Sprintf("%s_ref_%s", g.name, req.ID)
	outcome := strings.ToLower(strings.TrimSpace(req.SimulateOutcome))

	if outcome == "timeout" {
		// Record authoritative captured state in provider store to simulate delayed success
		// recoverable via status inquiry after client timeout.
		g.saveRecord(providerRef, domain.PaymentResult{
			PaymentID:         req.ID,
			Provider:          g.name,
			ProviderReference: providerRef,
			Status:            domain.PaymentStatusCaptured,
			Message:           "Captured at provider after delayed response",
			ProcessedAt:       time.Now().UTC(),
		})
		<-ctx.Done()
		return domain.PaymentResult{
			PaymentID:         req.ID,
			Provider:          g.name,
			ProviderReference: providerRef,
		}, ctx.Err()
	}

	if g.latency > 0 {
		select {
		case <-time.After(g.latency):
		case <-ctx.Done():
			return domain.PaymentResult{
				PaymentID:         req.ID,
				Provider:          g.name,
				ProviderReference: providerRef,
			}, ctx.Err()
		}
	}

	status := domain.PaymentStatusCaptured
	msg := "Payment captured by simulated provider"
	switch outcome {
	case "authorize":
		status = domain.PaymentStatusAuthorized
		msg = "Payment authorized by simulated provider"
	case "fail":
		status = domain.PaymentStatusFailed
		msg = "Payment declined by simulated provider"
	}

	result := domain.PaymentResult{
		PaymentID:         req.ID,
		Provider:          g.name,
		ProviderReference: providerRef,
		Status:            status,
		Message:           msg,
		ProcessedAt:       time.Now().UTC(),
	}
	g.saveRecord(providerRef, result)

	if status == domain.PaymentStatusFailed {
		return result, errors.New(msg)
	}
	return result, nil
}

func (g *SimulatedGateway) Inquire(ctx context.Context, req domain.InquiryRequest) (domain.PaymentResult, error) {
	if err := ctx.Err(); err != nil {
		return domain.PaymentResult{}, err
	}

	g.mu.RLock()
	rec, ok := g.records[req.ProviderReference]
	g.mu.RUnlock()
	if !ok {
		return domain.PaymentResult{}, ErrProviderReferenceNotFound
	}
	return rec, nil
}

func (g *SimulatedGateway) saveRecord(ref string, result domain.PaymentResult) {
	g.mu.Lock()
	defer g.mu.Unlock()
	g.records[ref] = result
}
