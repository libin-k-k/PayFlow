package security

import (
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"regexp"
	"strings"
)

var serviceIDPattern = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,62}$`)

// HTTPConfig holds the internal authentication and CORS settings for a service.
type HTTPConfig struct {
	Verifier       *Verifier
	AllowedOrigins []string
	MetricsToken   string
}

// LoadHTTPConfig reads INTERNAL_SERVICE_CLIENTS and CORS_ALLOWED_ORIGINS.
// It fails when no internal client is configured so that sensitive routes
// never start in an open state.
func LoadHTTPConfig(getenv func(string) string) (HTTPConfig, error) {
	secrets, err := ParseServiceClients(getenv("INTERNAL_SERVICE_CLIENTS"))
	if err != nil {
		return HTTPConfig{}, err
	}
	if len(secrets) == 0 {
		return HTTPConfig{}, errors.New("INTERNAL_SERVICE_CLIENTS is required")
	}

	origins, err := ParseOrigins(getenv("CORS_ALLOWED_ORIGINS"))
	if err != nil {
		return HTTPConfig{}, err
	}

	metricsToken, err := ParseMetricsToken(getenv("METRICS_TOKEN"))
	if err != nil {
		return HTTPConfig{}, err
	}

	return HTTPConfig{
		Verifier:       NewVerifier(secrets, DefaultMaxSkew),
		AllowedOrigins: origins,
		MetricsToken:   metricsToken,
	}, nil
}

// ParseMetricsToken requires a scrape token so /metrics is not public.
func ParseMetricsToken(raw string) (string, error) {
	token := strings.TrimSpace(raw)
	if len(token) < minSecretLength || strings.HasPrefix(strings.ToLower(token), "change-me") {
		return "", errors.New("METRICS_TOKEN is missing or too weak")
	}
	return token, nil
}

// RequireMetrics rejects scrapes that do not present the configured bearer token.
func RequireMetrics(token string, next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got := strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer ")
		if token == "" || got != token {
			writeError(w, http.StatusUnauthorized, "UNAUTHORIZED", "Metrics authentication failed.")
			return
		}
		next.ServeHTTP(w, r)
	})
}

// ParseServiceClients parses "service-id=secret,other-id=secret". Secrets must
// be at least 32 bytes and must not use the .env.example placeholder prefix.
// Error messages never include the secret value.
func ParseServiceClients(raw string) (map[string][]byte, error) {
	out := make(map[string][]byte)
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return out, nil
	}

	for _, entry := range strings.Split(raw, ",") {
		id, secret, ok := strings.Cut(strings.TrimSpace(entry), "=")
		if !ok {
			return nil, errors.New("INTERNAL_SERVICE_CLIENTS entries must use the format service-id=secret")
		}
		if !serviceIDPattern.MatchString(id) {
			return nil, errors.New("INTERNAL_SERVICE_CLIENTS contains an invalid service id")
		}
		if len(secret) < minSecretLength || strings.HasPrefix(strings.ToLower(secret), "change-me") {
			return nil, fmt.Errorf("secret for service %q is too weak; use at least %d random bytes", id, minSecretLength)
		}
		if _, dup := out[id]; dup {
			return nil, errors.New("INTERNAL_SERVICE_CLIENTS contains a duplicate service id")
		}
		out[id] = []byte(secret)
	}
	return out, nil
}

// ParseOrigins parses a comma-separated list of exact origins such as
// "https://merchant.example". Wildcards and paths are rejected.
func ParseOrigins(raw string) ([]string, error) {
	var out []string
	for _, entry := range strings.Split(raw, ",") {
		origin := strings.TrimSpace(entry)
		if origin == "" {
			continue
		}
		u, err := url.Parse(origin)
		if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" ||
			(u.Path != "" && u.Path != "/") || u.RawQuery != "" || u.User != nil {
			return nil, errors.New("CORS_ALLOWED_ORIGINS contains an invalid origin; use exact origins such as https://app.example")
		}
		out = append(out, u.Scheme+"://"+u.Host)
	}
	return out, nil
}

// CORS allows cross-origin reads only for the explicit origin allowlist.
// An empty allowlist means no browser origin is allowed.
func CORS(allowedOrigins []string) func(http.Handler) http.Handler {
	allowed := make(map[string]struct{}, len(allowedOrigins))
	for _, origin := range allowedOrigins {
		allowed[origin] = struct{}{}
	}

	return func(next http.Handler) http.Handler {
		return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			origin := r.Header.Get("Origin")
			_, originAllowed := allowed[origin]

			w.Header().Add("Vary", "Origin")
			if originAllowed {
				w.Header().Set("Access-Control-Allow-Origin", origin)
				w.Header().Set("Access-Control-Allow-Methods", "GET, POST, PUT, OPTIONS")
				w.Header().Set("Access-Control-Allow-Headers", "Content-Type, X-Request-ID, X-Correlation-ID")
				w.Header().Set("Access-Control-Max-Age", "600")
			}

			if r.Method == http.MethodOptions {
				if originAllowed {
					w.WriteHeader(http.StatusNoContent)
				} else {
					writeError(w, http.StatusForbidden, "FORBIDDEN", "Origin is not allowed.")
				}
				return
			}

			next.ServeHTTP(w, r)
		})
	}
}
