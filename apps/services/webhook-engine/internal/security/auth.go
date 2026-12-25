package security

import (
	"bytes"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Headers used for service-to-service request signing. Only trusted internal
// callers (Laravel Core) hold these secrets. Browsers must never receive them.
const (
	HeaderServiceID        = "X-PayFlow-Service-Id"
	HeaderServiceTimestamp = "X-PayFlow-Service-Timestamp"
	HeaderServiceNonce     = "X-PayFlow-Service-Nonce"
	HeaderServiceSignature = "X-PayFlow-Service-Signature"

	// MaxRequestBodyBytes caps internal request bodies before they are buffered.
	MaxRequestBodyBytes = 1 << 20

	// DefaultMaxSkew is the accepted clock drift and the replay protection window.
	DefaultMaxSkew = 5 * time.Minute

	defaultMaxNonces = 100_000
	maxNonceLength   = 128
	pruneInterval    = time.Minute
	minSecretLength  = 32
)

var (
	ErrMissingCredentials = errors.New("missing service credentials")
	ErrUnknownService     = errors.New("unknown service identity")
	ErrInvalidTimestamp   = errors.New("timestamp outside accepted window")
	ErrBadSignature       = errors.New("signature mismatch")
	ErrReplayedRequest    = errors.New("nonce already used")
	ErrNonceStoreFull     = errors.New("nonce store at capacity")
)

// Verifier authenticates internal service requests using HMAC-SHA256 over a
// canonical request string. Each request carries a timestamp and a unique
// nonce; signed nonces are remembered for the replay window.
type Verifier struct {
	secrets   map[string][]byte
	maxSkew   time.Duration
	maxNonces int

	mu        sync.Mutex
	nonces    map[string]time.Time
	lastPrune time.Time
}

// NewVerifier builds a verifier for the given service-id to secret map.
// A verifier with no secrets rejects every signed request.
func NewVerifier(secrets map[string][]byte, maxSkew time.Duration) *Verifier {
	if maxSkew <= 0 {
		maxSkew = DefaultMaxSkew
	}
	copied := make(map[string][]byte, len(secrets))
	for id, secret := range secrets {
		copied[id] = append([]byte(nil), secret...)
	}
	return &Verifier{
		secrets:   copied,
		maxSkew:   maxSkew,
		maxNonces: defaultMaxNonces,
		nonces:    make(map[string]time.Time),
	}
}

// Sign returns the hex HMAC-SHA256 signature for a request. Callers must send
// the same method, request URI, service id, timestamp, nonce, and body that
// were signed.
func Sign(secret []byte, method, requestURI, serviceID, timestamp, nonce string, body []byte) string {
	bodyDigest := sha256.Sum256(body)
	canonical := strings.Join([]string{
		method,
		requestURI,
		serviceID,
		timestamp,
		nonce,
		hex.EncodeToString(bodyDigest[:]),
	}, "\n")

	mac := hmac.New(sha256.New, secret)
	_, _ = mac.Write([]byte(canonical))
	return hex.EncodeToString(mac.Sum(nil))
}

// Require returns middleware that only lets requests through when the caller
// is authenticated and its service id is in allowed. Unauthenticated callers
// get 401; authenticated callers outside the allowlist get 403.
func (v *Verifier) Require(allowed ...string) func(http.Handler) http.Handler {
	allowSet := make(map[string]struct{}, len(allowed))
	for _, id := range allowed {
		allowSet[id] = struct{}{}
	}

	return func(next http.Handler) http.Handler {
		return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			r.Body = http.MaxBytesReader(w, r.Body, MaxRequestBodyBytes)
			body, err := io.ReadAll(r.Body)
			if err != nil {
				var tooLarge *http.MaxBytesError
				if errors.As(err, &tooLarge) {
					writeError(w, http.StatusRequestEntityTooLarge, "PAYLOAD_TOO_LARGE", "Request body exceeds the allowed size.")
					return
				}
				writeError(w, http.StatusBadRequest, "INVALID_PAYLOAD", "Request body could not be read.")
				return
			}
			r.Body = io.NopCloser(bytes.NewReader(body))

			serviceID, err := v.authenticate(r, body)
			if err != nil {
				if errors.Is(err, ErrNonceStoreFull) {
					writeError(w, http.StatusServiceUnavailable, "SERVICE_UNAVAILABLE", "Service is temporarily unavailable.")
					return
				}
				slog.Warn("internal request rejected",
					"service", "internal-auth",
					"operation", "authenticate",
					"result", "UNAUTHORIZED",
					"reason", err.Error(),
					"path", r.URL.Path,
				)
				writeError(w, http.StatusUnauthorized, "UNAUTHORIZED", "Service authentication failed.")
				return
			}

			if _, ok := allowSet[serviceID]; !ok {
				slog.Warn("internal request forbidden",
					"service", "internal-auth",
					"operation", "authorize",
					"caller", serviceID,
					"result", "FORBIDDEN",
					"path", r.URL.Path,
				)
				writeError(w, http.StatusForbidden, "FORBIDDEN", "Service is not allowed to call this endpoint.")
				return
			}

			next.ServeHTTP(w, r)
		})
	}
}

func (v *Verifier) authenticate(r *http.Request, body []byte) (string, error) {
	serviceID := r.Header.Get(HeaderServiceID)
	timestamp := r.Header.Get(HeaderServiceTimestamp)
	nonce := r.Header.Get(HeaderServiceNonce)
	signature := r.Header.Get(HeaderServiceSignature)

	if serviceID == "" || timestamp == "" || nonce == "" || signature == "" || len(nonce) > maxNonceLength {
		return "", ErrMissingCredentials
	}

	secret, ok := v.secrets[serviceID]
	if !ok {
		return "", ErrUnknownService
	}

	ts, err := strconv.ParseInt(timestamp, 10, 64)
	if err != nil {
		return "", ErrInvalidTimestamp
	}
	drift := time.Since(time.Unix(ts, 0))
	if drift < 0 {
		drift = -drift
	}
	if drift > v.maxSkew {
		return "", ErrInvalidTimestamp
	}

	expected := Sign(secret, r.Method, r.URL.RequestURI(), serviceID, timestamp, nonce, body)
	if !hmac.Equal([]byte(expected), []byte(signature)) {
		return "", ErrBadSignature
	}

	// Only signed requests reach the nonce store, so unauthenticated callers
	// cannot fill it up.
	if err := v.recordNonce(serviceID + ":" + nonce); err != nil {
		return "", err
	}
	return serviceID, nil
}

func (v *Verifier) recordNonce(key string) error {
	now := time.Now()

	v.mu.Lock()
	defer v.mu.Unlock()

	if expiry, seen := v.nonces[key]; seen && now.Before(expiry) {
		return ErrReplayedRequest
	}

	if now.Sub(v.lastPrune) >= pruneInterval || len(v.nonces) >= v.maxNonces {
		for k, expiry := range v.nonces {
			if !now.Before(expiry) {
				delete(v.nonces, k)
			}
		}
		v.lastPrune = now
	}
	if len(v.nonces) >= v.maxNonces {
		return ErrNonceStoreFull
	}

	// Remember the nonce for twice the skew so a request cannot be replayed
	// after its nonce is forgotten while its timestamp is still accepted.
	v.nonces[key] = now.Add(2*v.maxSkew + time.Second)
	return nil
}

func writeError(w http.ResponseWriter, status int, code, message string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_, _ = w.Write([]byte(`{"code":"` + code + `","message":"` + message + `"}` + "\n"))
}
