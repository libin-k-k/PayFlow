package routing

import (
	"errors"
	"strings"

	"github.com/payflow/payment-orchestrator/internal/domain"
	"github.com/payflow/payment-orchestrator/internal/providers"
	"github.com/payflow/payment-orchestrator/internal/resilience"
)

var ErrNoProviderAvailable = errors.New("no healthy payment provider available")

type Router struct {
	gateways []providers.Gateway
	breakers *resilience.CircuitBreakerRegistry
}

func NewRouter(breakers *resilience.CircuitBreakerRegistry, gateways ...providers.Gateway) *Router {
	if breakers == nil {
		breakers = resilience.NewCircuitBreakerRegistry(3, 0)
	}
	for _, g := range gateways {
		breakers.ForProvider(g.Name())
	}
	return &Router{
		gateways: gateways,
		breakers: breakers,
	}
}

func (r *Router) Select(req domain.PaymentRequest) (providers.Gateway, error) {
	method := strings.ToUpper(strings.TrimSpace(req.PaymentMethod))
	preferred := strings.ToLower(strings.TrimSpace(req.PreferredProvider))

	if preferred != "" {
		for _, g := range r.gateways {
			if strings.ToLower(g.Name()) == preferred && supportsMethod(g, method) && r.isHealthy(g.Name()) {
				return g, nil
			}
		}
	}

	for _, g := range r.gateways {
		if supportsMethod(g, method) && r.isHealthy(g.Name()) {
			return g, nil
		}
	}

	return nil, ErrNoProviderAvailable
}

func (r *Router) ByName(name string) (providers.Gateway, error) {
	target := strings.ToLower(strings.TrimSpace(name))
	for _, g := range r.gateways {
		if strings.ToLower(g.Name()) == target {
			return g, nil
		}
	}
	return nil, ErrNoProviderAvailable
}

// Route describes one provider in failover order.
type Route struct {
	Name     string   `json:"name"`
	Methods  []string `json:"methods"`
	Circuit  string   `json:"circuit"`
	Priority int      `json:"priority"`
}

// Plan returns the live provider order used by Select.
func (r *Router) Plan() []Route {
	out := make([]Route, 0, len(r.gateways))
	for i, g := range r.gateways {
		out = append(out, Route{
			Name:     g.Name(),
			Methods:  append([]string(nil), g.SupportedMethods()...),
			Circuit:  string(r.breakers.ForProvider(g.Name()).State()),
			Priority: i + 1,
		})
	}
	return out
}

func (r *Router) isHealthy(provider string) bool {
	return r.breakers.ForProvider(provider).Available()
}

func supportsMethod(g providers.Gateway, method string) bool {
	if method == "" {
		return true
	}
	for _, supported := range g.SupportedMethods() {
		if supported == method {
			return true
		}
	}
	return false
}
