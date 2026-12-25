package tests

import (
	"context"
	"encoding/json"
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/payflow/webhook-engine/internal/delivery"
)

var productionPolicy = delivery.OutboundPolicy{}

func TestValidateTargetURLRejectsUnsafeDestinations(t *testing.T) {
	cases := []struct {
		name string
		url  string
	}{
		{"localhost hostname", "https://localhost/hook"},
		{"localhost subdomain", "https://api.localhost/hook"},
		{"loopback IPv4", "https://127.0.0.1/hook"},
		{"loopback IPv4 with port", "https://127.0.0.2:8443/hook"},
		{"private 10/8", "https://10.0.0.5/hook"},
		{"private 192.168/16", "https://192.168.1.10/hook"},
		{"private 172.16/12", "https://172.16.0.9/hook"},
		{"carrier-grade NAT", "https://100.64.0.1/hook"},
		{"unspecified IPv4", "https://0.0.0.0/hook"},
		{"reserved class E", "https://240.0.0.1/hook"},
		{"benchmark range", "https://198.18.0.7/hook"},
		{"link-local IPv4", "https://169.254.10.10/hook"},
		{"cloud metadata IPv4", "https://169.254.169.254/latest/meta-data/"},
		{"loopback IPv6", "https://[::1]/hook"},
		{"unique local IPv6", "https://[fd00:ec2::254]/hook"},
		{"link-local IPv6", "https://[fe80::1]/hook"},
		{"multicast IPv6", "https://[ff02::1]/hook"},
		{"IPv4-mapped loopback", "https://[::ffff:127.0.0.1]/hook"},
		{"IPv4-mapped metadata", "https://[::ffff:169.254.169.254]/hook"},
		{"NAT64 embedding private", "https://[64:ff9b::a00:1]/hook"},
		{"6to4 embedding private", "https://[2002:c0a8:101::1]/hook"},
		{"GCP metadata hostname", "https://metadata.google.internal/computeMetadata/v1/"},
		{"local mDNS hostname", "https://printer.local/hook"},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			if err := productionPolicy.ValidateTargetURL(tc.url); err == nil {
				t.Fatalf("expected %q to be rejected", tc.url)
			}
		})
	}
}

func TestValidateTargetURLRejectsUnsupportedSchemes(t *testing.T) {
	for _, raw := range []string{
		"http://hooks.example.com/payflow",
		"file:///etc/passwd",
		"gopher://hooks.example.com/_GET",
		"ftp://hooks.example.com/payflow",
		"javascript:alert(1)",
	} {
		if err := productionPolicy.ValidateTargetURL(raw); err == nil {
			t.Fatalf("expected scheme of %q to be rejected", raw)
		}
	}
}

func TestValidateTargetURLRejectsMalformedURLs(t *testing.T) {
	for _, raw := range []string{
		"",
		"   ",
		"not a url",
		"https://",
		"https:///path-only",
		"https://user:pass@hooks.example.com/payflow",
		"https://hooks.example.com:0/payflow",
		"https://hooks.example.com:70000/payflow",
		"https://hooks.example.com:abc/payflow",
	} {
		if err := productionPolicy.ValidateTargetURL(raw); err == nil {
			t.Fatalf("expected malformed URL %q to be rejected", raw)
		}
	}
}

func TestValidateTargetURLAcceptsPublicHTTPS(t *testing.T) {
	for _, raw := range []string{
		"https://hooks.example.com/payflow",
		"https://merchant.example.org:8443/webhooks/payflow",
		"https://8.8.8.8/hook",
		"https://[2606:4700:4700::1111]/hook",
	} {
		if err := productionPolicy.ValidateTargetURL(raw); err != nil {
			t.Fatalf("expected public URL %q to be accepted, got %v", raw, err)
		}
	}
}

func TestDevelopmentPolicyOnlyRelaxesExplicitFlags(t *testing.T) {
	httpOnly := delivery.OutboundPolicy{AllowInsecureHTTP: true}
	if err := httpOnly.ValidateTargetURL("http://hooks.example.com/payflow"); err != nil {
		t.Fatalf("expected http allowed when AllowInsecureHTTP is set, got %v", err)
	}
	if err := httpOnly.ValidateTargetURL("https://127.0.0.1/hook"); err == nil {
		t.Fatalf("AllowInsecureHTTP must not allow private destinations")
	}
	if err := httpOnly.ValidateTargetURL("ftp://hooks.example.com/payflow"); err == nil {
		t.Fatalf("AllowInsecureHTTP must not allow other schemes")
	}
}

func TestIsBlockedAddressClassification(t *testing.T) {
	blocked := []string{
		"127.0.0.1", "10.1.2.3", "172.31.255.255", "192.168.0.1", "100.100.100.200",
		"0.0.0.0", "169.254.169.254", "224.0.0.1", "240.0.0.1", "255.255.255.255",
		"::", "::1", "fe80::1", "fc00::1", "fd00:ec2::254", "ff02::1",
		"::ffff:10.0.0.1", "64:ff9b::1", "2001:db8::1", "2002::1",
	}
	for _, raw := range blocked {
		if !delivery.IsBlockedAddress(netip.MustParseAddr(raw)) {
			t.Fatalf("expected %s to be blocked", raw)
		}
	}

	public := []string{"8.8.8.8", "1.1.1.1", "2606:4700:4700::1111"}
	for _, raw := range public {
		if delivery.IsBlockedAddress(netip.MustParseAddr(raw)) {
			t.Fatalf("expected %s to be allowed", raw)
		}
	}
}

func TestCheckDialAddressBlocksPrivateConnections(t *testing.T) {
	for _, addr := range []string{"127.0.0.1:443", "[::1]:443", "169.254.169.254:80", "10.0.0.2:443"} {
		if err := productionPolicy.CheckDialAddress(addr); !errors.Is(err, delivery.ErrTargetAddressBlocked) {
			t.Fatalf("expected %s to be blocked at dial time, got %v", addr, err)
		}
	}
	if err := productionPolicy.CheckDialAddress("8.8.8.8:443"); err != nil {
		t.Fatalf("expected public address to dial, got %v", err)
	}
}

// A hostname can pass URL validation and still resolve to a private address.
// The dial-time check must block that connection before any request is sent.
func TestOutboundClientBlocksHostnameResolvingToLoopback(t *testing.T) {
	var hits atomic.Int32
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		hits.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	_, port, err := net.SplitHostPort(strings.TrimPrefix(target.URL, "http://"))
	if err != nil {
		t.Fatalf("failed to parse test server address: %v", err)
	}

	client := delivery.NewOutboundClient(productionPolicy)
	req, _ := http.NewRequestWithContext(context.Background(), http.MethodPost, "http://localhost:"+port+"/", nil)
	resp, err := client.Do(req)
	if resp != nil {
		_ = resp.Body.Close()
	}
	if err == nil {
		t.Fatalf("expected connection to loopback via hostname to be blocked")
	}
	if !errors.Is(err, delivery.ErrTargetAddressBlocked) {
		t.Fatalf("expected ErrTargetAddressBlocked, got %v", err)
	}
	if hits.Load() != 0 {
		t.Fatalf("blocked destination received %d requests", hits.Load())
	}
}

func TestDispatchRejectsPrivateTargetWithoutNetworkActivity(t *testing.T) {
	var hits atomic.Int32
	target := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		hits.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer target.Close()

	engine := delivery.NewEngine(delivery.EngineConfig{MaxAttempts: 3, BaseBackoff: time.Millisecond})
	closeEngine(t, engine)
	res := engine.Dispatch(context.Background(), delivery.WebhookEvent{
		EventID:   "evt_ssrf_001",
		EventType: "payment.captured",
		TargetURL: target.URL, // http://127.0.0.1:port
		Secret:    "whsec_ssrf_test_value_long_enough",
		Payload:   json.RawMessage(`{"ok":true}`),
	})

	if res.Status != "REJECTED" {
		t.Fatalf("expected REJECTED, got %+v", res)
	}
	if hits.Load() != 0 {
		t.Fatalf("rejected target received %d requests", hits.Load())
	}
}

func TestRedirectsAreNotFollowed(t *testing.T) {
	var internalHits atomic.Int32
	internal := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		internalHits.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer internal.Close()

	redirector := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, internal.URL+"/secret", http.StatusFound)
	}))
	defer redirector.Close()

	engine := newLocalTestEngine()
	closeEngine(t, engine)
	res := engine.Dispatch(context.Background(), delivery.WebhookEvent{
		EventID:   "evt_redirect_001",
		EventType: "payment.captured",
		TargetURL: redirector.URL,
		Secret:    "whsec_redirect_test_value_long_enough",
		Payload:   json.RawMessage(`{"ok":true}`),
	})

	if res.Status != "DEAD_LETTERED" || res.Attempts != 1 {
		t.Fatalf("expected immediate DEAD_LETTERED on redirect, got %+v", res)
	}
	if !strings.Contains(res.LastError, "redirect") {
		t.Fatalf("expected redirect reason in last error, got %q", res.LastError)
	}
	if internalHits.Load() != 0 {
		t.Fatalf("redirect target was followed (%d hits)", internalHits.Load())
	}
}

func TestClientTimeoutsAreConfigured(t *testing.T) {
	client := delivery.NewOutboundClient(productionPolicy)
	if client.Timeout <= 0 || client.Timeout > 30*time.Second {
		t.Fatalf("unexpected overall timeout: %v", client.Timeout)
	}
	if client.CheckRedirect == nil {
		t.Fatalf("redirect policy must be set")
	}
	if err := client.CheckRedirect(nil, nil); !errors.Is(err, http.ErrUseLastResponse) {
		t.Fatalf("redirects must stop at the first response, got %v", err)
	}
}

func TestLoadOutboundPolicyRefusesOverridesInProduction(t *testing.T) {
	env := func(values map[string]string) func(string) string {
		return func(key string) string { return values[key] }
	}

	if _, err := delivery.LoadOutboundPolicy(env(map[string]string{"APP_ENV": "production", "WEBHOOK_ALLOW_PRIVATE_TARGETS": "true"})); err == nil {
		t.Fatalf("expected production override to be refused")
	}
	if _, err := delivery.LoadOutboundPolicy(env(map[string]string{"APP_ENV": "production", "WEBHOOK_ALLOW_HTTP_TARGETS": "true"})); err == nil {
		t.Fatalf("expected production http override to be refused")
	}

	policy, err := delivery.LoadOutboundPolicy(env(map[string]string{"APP_ENV": "local", "WEBHOOK_ALLOW_PRIVATE_TARGETS": "yes"}))
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if policy.AllowPrivateTargets {
		t.Fatalf("only the literal value \"true\" may enable overrides")
	}
}
