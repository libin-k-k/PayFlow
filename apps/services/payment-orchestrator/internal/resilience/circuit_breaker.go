package resilience

import (
	"context"
	"errors"
	"os"
	"strconv"
	"sync"
	"time"
)

var ErrCircuitOpen = errors.New("circuit breaker is open")

type CircuitState string

const (
	StateClosed   CircuitState = "CLOSED"
	StateOpen     CircuitState = "OPEN"
	StateHalfOpen CircuitState = "HALF_OPEN"
)

const (
	defaultFailureThreshold  = 3
	defaultSuccessThreshold  = 1
	defaultHalfOpenMaxProbes = 1
	defaultResetTimeout      = 30 * time.Second
)

// Config controls circuit breaker thresholds. Zero values fall back to defaults.
type Config struct {
	FailureThreshold  int
	SuccessThreshold  int
	HalfOpenMaxProbes int
	ResetTimeout      time.Duration
}

func (c Config) withDefaults() Config {
	if c.FailureThreshold <= 0 {
		c.FailureThreshold = defaultFailureThreshold
	}
	if c.SuccessThreshold <= 0 {
		c.SuccessThreshold = defaultSuccessThreshold
	}
	if c.HalfOpenMaxProbes <= 0 {
		c.HalfOpenMaxProbes = defaultHalfOpenMaxProbes
	}
	if c.ResetTimeout <= 0 {
		c.ResetTimeout = defaultResetTimeout
	}
	return c
}

// LoadConfig reads optional circuit breaker settings from the environment.
// Missing or invalid values keep the defaults.
func LoadConfig(getenv func(string) string) Config {
	if getenv == nil {
		getenv = os.Getenv
	}
	cfg := Config{}
	if v, err := strconv.Atoi(getenv("CIRCUIT_FAILURE_THRESHOLD")); err == nil {
		cfg.FailureThreshold = v
	}
	if v, err := strconv.Atoi(getenv("CIRCUIT_SUCCESS_THRESHOLD")); err == nil {
		cfg.SuccessThreshold = v
	}
	if v, err := strconv.Atoi(getenv("CIRCUIT_HALF_OPEN_MAX_PROBES")); err == nil {
		cfg.HalfOpenMaxProbes = v
	}
	if v, err := time.ParseDuration(getenv("CIRCUIT_RESET_TIMEOUT")); err == nil {
		cfg.ResetTimeout = v
	}
	return cfg.withDefaults()
}

type Policy interface {
	Execute(ctx context.Context, fn func(context.Context) error) error
}

type PassThroughPolicy struct{}

func (PassThroughPolicy) Execute(ctx context.Context, fn func(context.Context) error) error {
	return fn(ctx)
}

type CircuitBreaker struct {
	mu                sync.Mutex
	state             CircuitState
	failureCount      int
	halfOpenSuccesses int
	halfOpenInFlight  int
	failureThreshold  int
	successThreshold  int
	halfOpenMaxProbes int
	resetTimeout      time.Duration
	lastFailureAt     time.Time
	now               func() time.Time
}

func NewCircuitBreaker(failureThreshold int, resetTimeout time.Duration) *CircuitBreaker {
	return NewCircuitBreakerWithConfig(Config{
		FailureThreshold: failureThreshold,
		ResetTimeout:     resetTimeout,
	})
}

func NewCircuitBreakerWithConfig(cfg Config) *CircuitBreaker {
	cfg = cfg.withDefaults()
	return &CircuitBreaker{
		state:             StateClosed,
		failureThreshold:  cfg.FailureThreshold,
		successThreshold:  cfg.SuccessThreshold,
		halfOpenMaxProbes: cfg.HalfOpenMaxProbes,
		resetTimeout:      cfg.ResetTimeout,
		now:               time.Now,
	}
}

func (cb *CircuitBreaker) State() CircuitState {
	cb.mu.Lock()
	defer cb.mu.Unlock()
	cb.maybeEnterHalfOpenLocked()
	return cb.state
}

// Available reports whether a call would currently be admitted, without
// claiming a half-open probe slot. Routing uses this so a provider whose
// probe budget is exhausted is treated as unavailable.
func (cb *CircuitBreaker) Available() bool {
	cb.mu.Lock()
	defer cb.mu.Unlock()
	cb.maybeEnterHalfOpenLocked()

	switch cb.state {
	case StateClosed:
		return true
	case StateHalfOpen:
		return cb.halfOpenInFlight < cb.halfOpenMaxProbes
	default:
		return false
	}
}

// Allow admits a call and, in HALF_OPEN, claims one probe slot.
// Every successful Allow must be paired with RecordSuccess or RecordFailure.
func (cb *CircuitBreaker) Allow() bool {
	cb.mu.Lock()
	defer cb.mu.Unlock()
	cb.maybeEnterHalfOpenLocked()

	switch cb.state {
	case StateClosed:
		return true
	case StateHalfOpen:
		if cb.halfOpenInFlight >= cb.halfOpenMaxProbes {
			return false
		}
		cb.halfOpenInFlight++
		return true
	default:
		return false
	}
}

func (cb *CircuitBreaker) RecordSuccess() {
	cb.mu.Lock()
	defer cb.mu.Unlock()

	switch cb.state {
	case StateHalfOpen:
		cb.releaseProbeLocked()
		cb.halfOpenSuccesses++
		if cb.halfOpenSuccesses >= cb.successThreshold {
			cb.closeLocked()
		}
	case StateClosed:
		cb.failureCount = 0
	}
	// OPEN: ignore a late success so an in-flight call cannot close the breaker.
}

func (cb *CircuitBreaker) RecordFailure() {
	cb.mu.Lock()
	defer cb.mu.Unlock()

	switch cb.state {
	case StateHalfOpen:
		cb.releaseProbeLocked()
		cb.openLocked()
	case StateClosed:
		cb.failureCount++
		cb.lastFailureAt = cb.now()
		if cb.failureCount >= cb.failureThreshold {
			cb.openLocked()
		}
	}
}

func (cb *CircuitBreaker) Execute(ctx context.Context, fn func(context.Context) error) error {
	if !cb.Allow() {
		return ErrCircuitOpen
	}

	recorded := false
	defer func() {
		if !recorded {
			cb.RecordFailure()
		}
	}()

	if err := fn(ctx); err != nil {
		cb.RecordFailure()
		recorded = true
		return err
	}
	cb.RecordSuccess()
	recorded = true
	return nil
}

func (cb *CircuitBreaker) maybeEnterHalfOpenLocked() {
	if cb.state == StateOpen && cb.now().Sub(cb.lastFailureAt) >= cb.resetTimeout {
		cb.state = StateHalfOpen
		cb.halfOpenInFlight = 0
		cb.halfOpenSuccesses = 0
	}
}

func (cb *CircuitBreaker) releaseProbeLocked() {
	if cb.halfOpenInFlight > 0 {
		cb.halfOpenInFlight--
	}
}

func (cb *CircuitBreaker) openLocked() {
	cb.state = StateOpen
	cb.lastFailureAt = cb.now()
	cb.halfOpenInFlight = 0
	cb.halfOpenSuccesses = 0
}

func (cb *CircuitBreaker) closeLocked() {
	cb.state = StateClosed
	cb.failureCount = 0
	cb.halfOpenInFlight = 0
	cb.halfOpenSuccesses = 0
}

type CircuitBreakerRegistry struct {
	mu       sync.Mutex
	breakers map[string]*CircuitBreaker
	cfg      Config
}

func NewCircuitBreakerRegistry(failureThreshold int, resetTimeout time.Duration) *CircuitBreakerRegistry {
	return NewCircuitBreakerRegistryWithConfig(Config{
		FailureThreshold: failureThreshold,
		ResetTimeout:     resetTimeout,
	})
}

func NewCircuitBreakerRegistryWithConfig(cfg Config) *CircuitBreakerRegistry {
	return &CircuitBreakerRegistry{
		breakers: make(map[string]*CircuitBreaker),
		cfg:      cfg.withDefaults(),
	}
}

func (r *CircuitBreakerRegistry) ForProvider(provider string) *CircuitBreaker {
	r.mu.Lock()
	defer r.mu.Unlock()

	if cb, ok := r.breakers[provider]; ok {
		return cb
	}
	cb := NewCircuitBreakerWithConfig(r.cfg)
	r.breakers[provider] = cb
	return cb
}

func (r *CircuitBreakerRegistry) States() map[string]CircuitState {
	r.mu.Lock()
	defer r.mu.Unlock()

	out := make(map[string]CircuitState, len(r.breakers))
	for name, cb := range r.breakers {
		out[name] = cb.State()
	}
	return out
}
