package tests

import (
	"testing"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
)

// newLocalTestEngine builds an engine that may reach httptest servers on
// loopback over plain HTTP. Production code never enables these flags; the
// config loader refuses them when APP_ENV=production.
func newLocalTestEngine() *delivery.Engine {
	return delivery.NewEngine(delivery.EngineConfig{
		MaxAttempts: 3,
		BaseBackoff: 5 * time.Millisecond,
		Outbound: delivery.OutboundPolicy{
			AllowInsecureHTTP:   true,
			AllowPrivateTargets: true,
		},
	})
}

func closeEngine(t *testing.T, engine *delivery.Engine) {
	t.Helper()
	t.Cleanup(func() { _ = engine.Close() })
}

func registerLocalEndpoint(t *testing.T, engine *delivery.Engine, id, merchantID, url, secret string) {
	t.Helper()
	if err := engine.RegisterEndpoint(delivery.Endpoint{
		ID:         id,
		MerchantID: merchantID,
		URL:        url,
		Secret:     secret,
		Status:     delivery.EndpointActive,
	}); err != nil {
		t.Fatalf("register endpoint: %v", err)
	}
}
