package tests

import (
	"bufio"
	"io"
	"net"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/payflow/risk-engine/internal/scoring"
)

func TestRedisWindowsShareVelocityAndDuplicates(t *testing.T) {
	addr, closeFn := startFakeRedis(t)
	defer closeFn()

	env := func(key string) string {
		switch key {
		case "RISK_FINGERPRINT_SECRET":
			return "risk_fingerprint_secret_for_tests_012345"
		case "REDIS_HOST":
			host, _, _ := net.SplitHostPort(addr)
			return host
		case "REDIS_PORT":
			_, port, _ := net.SplitHostPort(addr)
			return port
		default:
			return ""
		}
	}

	first, err := scoring.NewEvaluatorFromEnv(env)
	if err != nil {
		t.Fatalf("open first evaluator: %v", err)
	}
	second, err := scoring.NewEvaluatorFromEnv(env)
	if err != nil {
		t.Fatalf("open second evaluator: %v", err)
	}

	req := scoring.EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   25000,
		Currency:      "INR",
		IPAddress:     "203.0.113.40",
		CustomerEmail: "shared@example.com",
	}

	for i := 0; i < 5; i++ {
		got := first.Evaluate(req)
		if got.Decision != scoring.DecisionApprove {
			t.Fatalf("attempt %d: expected approve, got %+v", i+1, got)
		}
		req.CustomerEmail = "shared-" + strconv.Itoa(i) + "@example.com"
	}

	req.CustomerEmail = "shared-final@example.com"
	velocity := second.Evaluate(req)
	if velocity.Decision != scoring.DecisionManualReview {
		t.Fatalf("second instance must see shared IP velocity, got %+v", velocity)
	}

	dupReq := scoring.EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   18000,
		Currency:      "INR",
		IPAddress:     "203.0.113.41",
		CustomerEmail: "dup@example.com",
	}
	if got := first.Evaluate(dupReq); got.Decision != scoring.DecisionApprove {
		t.Fatalf("first duplicate window hit should approve, got %+v", got)
	}
	dup := second.Evaluate(dupReq)
	found := false
	for _, reason := range dup.Reasons {
		if reason.Code == "DUPLICATE_FINGERPRINT" {
			found = true
		}
	}
	if !found {
		t.Fatalf("second instance must see shared duplicate fingerprint, got %+v", dup)
	}
}

func TestProductionRequiresRedis(t *testing.T) {
	_, err := scoring.NewEvaluatorFromEnv(func(key string) string {
		if key == "APP_ENV" {
			return "production"
		}
		if key == "RISK_FINGERPRINT_SECRET" {
			return "risk_fingerprint_secret_for_tests_012345"
		}
		return ""
	})
	if err == nil {
		t.Fatal("production must require REDIS_HOST")
	}
}

type fakeRedis struct {
	mu     sync.Mutex
	kv     map[string]string
	expiry map[string]time.Time
	zsets  map[string]map[string]float64
}

func startFakeRedis(t *testing.T) (string, func()) {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("listen: %v", err)
	}
	store := &fakeRedis{
		kv:     map[string]string{},
		expiry: map[string]time.Time{},
		zsets:  map[string]map[string]float64{},
	}
	done := make(chan struct{})
	go func() {
		for {
			conn, err := ln.Accept()
			if err != nil {
				select {
				case <-done:
					return
				default:
					return
				}
			}
			go store.serve(conn)
		}
	}()
	return ln.Addr().String(), func() {
		close(done)
		_ = ln.Close()
	}
}

func (f *fakeRedis) serve(conn net.Conn) {
	defer conn.Close()
	r := bufio.NewReader(conn)
	for {
		args, err := readFakeArray(r)
		if err != nil {
			return
		}
		reply := f.handle(args)
		if _, err := io.WriteString(conn, reply); err != nil {
			return
		}
	}
}

func (f *fakeRedis) handle(args []string) string {
	if len(args) == 0 {
		return "-ERR empty\r\n"
	}
	cmd := strings.ToUpper(args[0])
	f.mu.Lock()
	defer f.mu.Unlock()
	f.evictExpiredLocked()
	switch cmd {
	case "PING":
		return "+PONG\r\n"
	case "AUTH":
		return "+OK\r\n"
	case "GET":
		val, ok := f.kv[args[1]]
		if !ok {
			return "$-1\r\n"
		}
		return bulk(val)
	case "SET":
		key, val := args[1], args[2]
		nx := false
		var ttl time.Duration
		for i := 3; i < len(args); i++ {
			switch strings.ToUpper(args[i]) {
			case "NX":
				nx = true
			case "PX":
				if i+1 < len(args) {
					ms, _ := strconv.Atoi(args[i+1])
					ttl = time.Duration(ms) * time.Millisecond
					i++
				}
			}
		}
		if nx {
			if _, exists := f.kv[key]; exists {
				return "$-1\r\n"
			}
		}
		f.kv[key] = val
		if ttl > 0 {
			f.expiry[key] = time.Now().Add(ttl)
		}
		return "+OK\r\n"
	case "ZADD":
		score, _ := strconv.ParseFloat(args[2], 64)
		if f.zsets[args[1]] == nil {
			f.zsets[args[1]] = map[string]float64{}
		}
		f.zsets[args[1]][args[3]] = score
		return ":1\r\n"
	case "ZREMRANGEBYSCORE":
		max, _ := strconv.ParseFloat(args[3], 64)
		removed := 0
		for member, score := range f.zsets[args[1]] {
			if score <= max {
				delete(f.zsets[args[1]], member)
				removed++
			}
		}
		return ":" + strconv.Itoa(removed) + "\r\n"
	case "ZCARD":
		return ":" + strconv.Itoa(len(f.zsets[args[1]])) + "\r\n"
	case "PEXPIRE":
		ms, _ := strconv.Atoi(args[2])
		f.expiry[args[1]] = time.Now().Add(time.Duration(ms) * time.Millisecond)
		return ":1\r\n"
	default:
		return "-ERR unknown\r\n"
	}
}

func (f *fakeRedis) evictExpiredLocked() {
	now := time.Now()
	for key, until := range f.expiry {
		if now.After(until) {
			delete(f.kv, key)
			delete(f.zsets, key)
			delete(f.expiry, key)
		}
	}
}

func bulk(val string) string {
	return "$" + strconv.Itoa(len(val)) + "\r\n" + val + "\r\n"
}

func readFakeArray(r *bufio.Reader) ([]string, error) {
	line, err := r.ReadString('\n')
	if err != nil {
		return nil, err
	}
	n, err := strconv.Atoi(strings.TrimSpace(strings.TrimPrefix(line, "*")))
	if err != nil {
		return nil, err
	}
	out := make([]string, 0, n)
	for i := 0; i < n; i++ {
		header, err := r.ReadString('\n')
		if err != nil {
			return nil, err
		}
		header = strings.TrimSpace(header)
		if !strings.HasPrefix(header, "$") {
			return nil, io.ErrUnexpectedEOF
		}
		size, err := strconv.Atoi(strings.TrimPrefix(header, "$"))
		if err != nil {
			return nil, err
		}
		buf := make([]byte, size+2)
		if _, err := io.ReadFull(r, buf); err != nil {
			return nil, err
		}
		out = append(out, string(buf[:size]))
	}
	return out, nil
}
