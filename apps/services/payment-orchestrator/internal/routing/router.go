package routing

import (
	"errors"

	"github.com/payflow/payment-orchestrator/internal/domain"
	"github.com/payflow/payment-orchestrator/internal/providers"
)

var ErrNoProviderAvailable = errors.New("no payment provider available")

type Router struct {
	gateways []providers.Gateway
}

func NewRouter(gateways ...providers.Gateway) *Router {
	return &Router{gateways: gateways}
}

func (r *Router) Select(_ domain.PaymentRequest) (providers.Gateway, error) {
	if len(r.gateways) == 0 {
		return nil, ErrNoProviderAvailable
	}
	return r.gateways[0], nil
}
