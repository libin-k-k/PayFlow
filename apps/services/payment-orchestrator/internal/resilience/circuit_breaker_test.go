package resilience

import (
	"context"
	"errors"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func TestHalfOpenAdmitsOnlyConfiguredProbeCount(t *testing.T) {
	cb := NewCircuitBreakerWithConfig(Config{
		FailureThreshold:  1,
		SuccessThreshold:  1,
		HalfOpenMaxProbes: 1,
		ResetTimeout:      20 * time.Millisecond,
	})
	now := time.Unix(1_700_000_000, 0)
	cb.now = func() time.Time { return now }

	cb.RecordFailure()
	if cb.State() != StateOpen {
		t.Fatalf("expected OPEN after failure threshold, got %s", cb.State())
	}
	if cb.Allow() {
		t.Fatal("OPEN breaker must reject calls")
	}

	now = now.Add(20 * time.Millisecond)
	if cb.State() != StateHalfOpen {
		t.Fatalf("expected HALF_OPEN after reset timeout, got %s", cb.State())
	}

	if !cb.Allow() {
		t.Fatal("first half-open probe should be admitted")
	}
	if cb.Allow() {
		t.Fatal("second concurrent half-open probe must be rejected")
	}
	if cb.Available() {
		t.Fatal("provider with an in-flight probe must not look available")
	}

	cb.RecordSuccess()
	if cb.State() != StateClosed {
		t.Fatalf("expected CLOSED after successful probe, got %s", cb.State())
	}
	if !cb.Allow() {
		t.Fatal("CLOSED breaker should admit traffic")
	}
}

func TestHalfOpenRequiresSuccessThresholdBeforeClosing(t *testing.T) {
	cb := NewCircuitBreakerWithConfig(Config{
		FailureThreshold:  1,
		SuccessThreshold:  2,
		HalfOpenMaxProbes: 1,
		ResetTimeout:      time.Millisecond,
	})
	now := time.Unix(1_700_000_000, 0)
	cb.now = func() time.Time { return now }

	cb.RecordFailure()
	now = now.Add(time.Millisecond)

	if !cb.Allow() {
		t.Fatal("first probe should be admitted")
	}
	cb.RecordSuccess()
	if cb.State() != StateHalfOpen {
		t.Fatalf("one success must keep HALF_OPEN when threshold is 2, got %s", cb.State())
	}

	if !cb.Allow() {
		t.Fatal("second sequential probe should be admitted after the first completed")
	}
	cb.RecordSuccess()
	if cb.State() != StateClosed {
		t.Fatalf("expected CLOSED after success threshold, got %s", cb.State())
	}
}

func TestHalfOpenFailureReopensImmediately(t *testing.T) {
	cb := NewCircuitBreakerWithConfig(Config{
		FailureThreshold:  1,
		HalfOpenMaxProbes: 1,
		ResetTimeout:      time.Millisecond,
	})
	now := time.Unix(1_700_000_000, 0)
	cb.now = func() time.Time { return now }

	cb.RecordFailure()
	now = now.Add(time.Millisecond)

	if !cb.Allow() {
		t.Fatal("probe should be admitted")
	}
	cb.RecordFailure()
	if cb.State() != StateOpen {
		t.Fatalf("failed probe must reopen the breaker, got %s", cb.State())
	}
	if cb.Allow() {
		t.Fatal("reopened breaker must reject calls until the reset timeout")
	}
}

func TestLateSuccessDoesNotCloseOpenBreaker(t *testing.T) {
	cb := NewCircuitBreaker(1, time.Second)
	if !cb.Allow() {
		t.Fatal("closed breaker should admit")
	}
	cb.RecordFailure()
	if cb.State() != StateOpen {
		t.Fatalf("expected OPEN, got %s", cb.State())
	}

	cb.RecordSuccess()
	if cb.State() != StateOpen {
		t.Fatalf("late success must not close an OPEN breaker, got %s", cb.State())
	}
}

func TestConcurrentHalfOpenProbesAreBounded(t *testing.T) {
	cb := NewCircuitBreakerWithConfig(Config{
		FailureThreshold:  1,
		SuccessThreshold:  1,
		HalfOpenMaxProbes: 2,
		ResetTimeout:      time.Millisecond,
	})
	now := time.Unix(1_700_000_000, 0)
	cb.now = func() time.Time { return now }
	cb.RecordFailure()
	now = now.Add(time.Millisecond)

	const workers = 32
	var admitted atomic.Int32
	var rejected atomic.Int32
	start := make(chan struct{})
	var wg sync.WaitGroup
	wg.Add(workers)

	for i := 0; i < workers; i++ {
		go func() {
			defer wg.Done()
			<-start
			if cb.Allow() {
				admitted.Add(1)
				return
			}
			rejected.Add(1)
		}()
	}

	close(start)
	wg.Wait()

	if got := admitted.Load(); got != 2 {
		t.Fatalf("expected exactly 2 admitted probes, got %d", got)
	}
	if got := rejected.Load(); got != workers-2 {
		t.Fatalf("expected %d rejected calls, got %d", workers-2, got)
	}
}

func TestConcurrentExecuteIsRaceFree(t *testing.T) {
	cb := NewCircuitBreakerWithConfig(Config{
		FailureThreshold:  5,
		SuccessThreshold:  2,
		HalfOpenMaxProbes: 2,
		ResetTimeout:      5 * time.Millisecond,
	})

	const workers = 40
	var wg sync.WaitGroup
	wg.Add(workers)
	for i := 0; i < workers; i++ {
		go func(i int) {
			defer wg.Done()
			_ = cb.Execute(context.Background(), func(context.Context) error {
				if i%3 == 0 {
					return errors.New("provider error")
				}
				return nil
			})
		}(i)
	}
	wg.Wait()

	state := cb.State()
	if state != StateClosed && state != StateOpen && state != StateHalfOpen {
		t.Fatalf("unexpected state %s", state)
	}
}

func TestExecuteReleasesProbeOnPanic(t *testing.T) {
	cb := NewCircuitBreakerWithConfig(Config{
		FailureThreshold:  1,
		HalfOpenMaxProbes: 1,
		ResetTimeout:      time.Millisecond,
	})
	now := time.Unix(1_700_000_000, 0)
	cb.now = func() time.Time { return now }
	cb.RecordFailure()
	now = now.Add(time.Millisecond)

	func() {
		defer func() { _ = recover() }()
		_ = cb.Execute(context.Background(), func(context.Context) error {
			panic("provider panic")
		})
	}()

	if cb.State() != StateOpen {
		t.Fatalf("panic during a probe must reopen the breaker, got %s", cb.State())
	}
}

func TestLoadConfigFallsBackToDefaults(t *testing.T) {
	cfg := LoadConfig(func(string) string { return "" })
	if cfg.FailureThreshold != 3 || cfg.SuccessThreshold != 1 || cfg.HalfOpenMaxProbes != 1 {
		t.Fatalf("unexpected defaults: %+v", cfg)
	}
	if cfg.ResetTimeout != 30*time.Second {
		t.Fatalf("unexpected reset timeout: %s", cfg.ResetTimeout)
	}

	cfg = LoadConfig(func(key string) string {
		switch key {
		case "CIRCUIT_FAILURE_THRESHOLD":
			return "5"
		case "CIRCUIT_SUCCESS_THRESHOLD":
			return "2"
		case "CIRCUIT_HALF_OPEN_MAX_PROBES":
			return "3"
		case "CIRCUIT_RESET_TIMEOUT":
			return "15s"
		default:
			return ""
		}
	})
	if cfg.FailureThreshold != 5 || cfg.SuccessThreshold != 2 || cfg.HalfOpenMaxProbes != 3 || cfg.ResetTimeout != 15*time.Second {
		t.Fatalf("env overrides not applied: %+v", cfg)
	}
}
