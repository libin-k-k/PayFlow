package delivery

import (
	"errors"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"strconv"
	"strings"
	"syscall"
	"time"
)

var (
	ErrTargetURLInvalid     = errors.New("target_url is not a valid URL")
	ErrTargetSchemeBlocked  = errors.New("target_url must use https")
	ErrTargetAddressBlocked = errors.New("target address is not allowed")
)

const (
	maxDrainBytes    = 64 << 10
	dialTimeout      = 5 * time.Second
	tlsHandshakeWait = 5 * time.Second
	responseWait     = 5 * time.Second
	overallTimeout   = 10 * time.Second
)

// OutboundPolicy controls where webhook deliveries may be sent.
//
// The zero value is the production policy: HTTPS only, and no loopback,
// private, link-local, multicast, reserved, or metadata destinations. The
// Allow* flags exist for local development and tests. LoadOutboundPolicy
// refuses them when APP_ENV=production.
type OutboundPolicy struct {
	AllowInsecureHTTP   bool
	AllowPrivateTargets bool
}

// blockedPrefixes covers reserved ranges that the net/netip helpers do not
// classify as private or special on their own.
var blockedPrefixes = mustPrefixes(
	"0.0.0.0/8",       // "this" network
	"100.64.0.0/10",   // carrier-grade NAT
	"192.0.0.0/24",    // IETF protocol assignments
	"192.0.2.0/24",    // TEST-NET-1
	"198.18.0.0/15",   // benchmarking
	"198.51.100.0/24", // TEST-NET-2
	"203.0.113.0/24",  // TEST-NET-3
	"240.0.0.0/4",     // reserved, includes broadcast
	"::/96",           // IPv4-compatible (deprecated) and ::1
	"64:ff9b::/96",    // NAT64, can embed private IPv4
	"100::/64",        // discard-only
	"2001:db8::/32",   // documentation
	"2002::/16",       // 6to4, can embed private IPv4
)

func mustPrefixes(cidrs ...string) []netip.Prefix {
	out := make([]netip.Prefix, 0, len(cidrs))
	for _, cidr := range cidrs {
		out = append(out, netip.MustParsePrefix(cidr))
	}
	return out
}

// LoadOutboundPolicy reads the WEBHOOK_ALLOW_* overrides. Anything other than
// "true" keeps the strict default.
func LoadOutboundPolicy(getenv func(string) string) (OutboundPolicy, error) {
	policy := OutboundPolicy{
		AllowInsecureHTTP:   strings.EqualFold(strings.TrimSpace(getenv("WEBHOOK_ALLOW_HTTP_TARGETS")), "true"),
		AllowPrivateTargets: strings.EqualFold(strings.TrimSpace(getenv("WEBHOOK_ALLOW_PRIVATE_TARGETS")), "true"),
	}
	if strings.EqualFold(strings.TrimSpace(getenv("APP_ENV")), "production") &&
		(policy.AllowInsecureHTTP || policy.AllowPrivateTargets) {
		return OutboundPolicy{}, errors.New("WEBHOOK_ALLOW_* overrides are not allowed when APP_ENV=production")
	}
	return policy, nil
}

// IsBlockedAddress reports whether a destination IP must never receive a
// webhook. IPv4-mapped IPv6 addresses are unmapped before the check.
func IsBlockedAddress(addr netip.Addr) bool {
	addr = addr.Unmap()
	if !addr.IsValid() {
		return true
	}
	if addr.IsLoopback() || addr.IsPrivate() || addr.IsUnspecified() ||
		addr.IsMulticast() || addr.IsLinkLocalUnicast() || addr.IsLinkLocalMulticast() ||
		addr.IsInterfaceLocalMulticast() {
		return true
	}
	for _, prefix := range blockedPrefixes {
		if prefix.Contains(addr) {
			return true
		}
	}
	return false
}

// ValidateTargetURL checks a webhook target before any network activity.
// It does not resolve DNS. Resolved addresses are checked again at dial time
// by CheckDialAddress, which blocks DNS rebinding.
func (p OutboundPolicy) ValidateTargetURL(raw string) error {
	if strings.TrimSpace(raw) == "" {
		return ErrTargetURLInvalid
	}

	u, err := url.Parse(raw)
	if err != nil || u.Opaque != "" || u.Host == "" || u.User != nil {
		return ErrTargetURLInvalid
	}

	switch u.Scheme {
	case "https":
	case "http":
		if !p.AllowInsecureHTTP {
			return ErrTargetSchemeBlocked
		}
	default:
		return ErrTargetSchemeBlocked
	}

	host := u.Hostname()
	if host == "" {
		return ErrTargetURLInvalid
	}
	if port := u.Port(); port != "" {
		n, err := strconv.Atoi(port)
		if err != nil || n < 1 || n > 65535 {
			return ErrTargetURLInvalid
		}
	}

	if p.AllowPrivateTargets {
		return nil
	}
	if addr, err := netip.ParseAddr(host); err == nil {
		if IsBlockedAddress(addr) {
			return ErrTargetAddressBlocked
		}
		return nil
	}
	if isLocalHostname(host) {
		return ErrTargetAddressBlocked
	}
	return nil
}

func isLocalHostname(host string) bool {
	h := strings.TrimSuffix(strings.ToLower(host), ".")
	return h == "localhost" ||
		strings.HasSuffix(h, ".localhost") ||
		strings.HasSuffix(h, ".local") ||
		strings.HasSuffix(h, ".internal") ||
		strings.HasSuffix(h, ".localdomain")
}

// CheckDialAddress validates the concrete "ip:port" that the dialer is about
// to connect to. Because it runs after DNS resolution on every connection
// attempt, a hostname that resolves to a private address is blocked even when
// the initial URL looked public.
func (p OutboundPolicy) CheckDialAddress(address string) error {
	if p.AllowPrivateTargets {
		return nil
	}
	host, _, err := net.SplitHostPort(address)
	if err != nil {
		return ErrTargetAddressBlocked
	}
	addr, err := netip.ParseAddr(host)
	if err != nil || IsBlockedAddress(addr) {
		return ErrTargetAddressBlocked
	}
	return nil
}

// NewOutboundClient returns an HTTP client for webhook delivery. It disables
// proxies (which would bypass dial-time checks), refuses redirects, applies
// connection, TLS, response-header, and overall timeouts, and runs
// CheckDialAddress on every connection.
func NewOutboundClient(policy OutboundPolicy) *http.Client {
	dialer := &net.Dialer{
		Timeout:   dialTimeout,
		KeepAlive: 30 * time.Second,
		Control: func(_, address string, _ syscall.RawConn) error {
			return policy.CheckDialAddress(address)
		},
	}

	transport := &http.Transport{
		Proxy:                  nil,
		DialContext:            dialer.DialContext,
		TLSHandshakeTimeout:    tlsHandshakeWait,
		ResponseHeaderTimeout:  responseWait,
		IdleConnTimeout:        30 * time.Second,
		MaxResponseHeaderBytes: maxDrainBytes,
	}

	return &http.Client{
		Transport: transport,
		Timeout:   overallTimeout,
		CheckRedirect: func(_ *http.Request, _ []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}
}

func drainAndClose(body io.ReadCloser) error {
	_, _ = io.Copy(io.Discard, io.LimitReader(body, maxDrainBytes))
	return body.Close()
}

func rejectedResult(eventID string, err error) DeliveryResult {
	return DeliveryResult{
		EventID:     eventID,
		Status:      "REJECTED",
		LastError:   err.Error(),
		CompletedAt: time.Now().UTC(),
	}
}
