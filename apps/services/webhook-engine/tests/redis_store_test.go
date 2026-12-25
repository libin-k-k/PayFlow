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

	"github.com/payflow/webhook-engine/internal/delivery"
)

func TestRedisStoreSharesClaimsAcrossClients(t *testing.T) {
	addr, closeFn := startFakeRedis(t)
	defer closeFn()

	key := []byte("webhook_state_key_for_tests_0123456789")
	first, err := delivery.OpenRedisStore(addr, "", key, nil)
	if err != nil {
		t.Fatalf("open first store: %v", err)
	}
	defer first.Close()
	second, err := delivery.OpenRedisStore(addr, "", key, nil)
	if err != nil {
		t.Fatalf("open second store: %v", err)
	}
	defer second.Close()

	rec := delivery.Record{
		EventID:     "evt_redis_001",
		MerchantID:  "mch_acme_01",
		EndpointID:  "mwe_acme",
		EventType:   "payment.captured",
		TargetURL:   "https://hooks.acme.test/payflow",
		Secret:      "whsec_redis",
		Payload:     []byte(`{"ok":true}`),
		Status:      delivery.StatusPending,
		NextRetryAt: time.Now().UTC(),
		CreatedAt:   time.Now().UTC(),
		UpdatedAt:   time.Now().UTC(),
	}
	if _, claimed, err := first.Claim(rec); err != nil || !claimed {
		t.Fatalf("first claim: claimed=%v err=%v", claimed, err)
	}
	existing, claimed, err := second.Claim(rec)
	if err != nil {
		t.Fatalf("second claim: %v", err)
	}
	if claimed {
		t.Fatal("second instance must not claim the same event_id")
	}
	if existing.Secret != "whsec_redis" {
		t.Fatalf("expected shared secret, got %q", existing.Secret)
	}

	due, ok, err := second.ClaimDue(time.Now().UTC().Add(time.Second), 5*time.Second, "worker-b")
	if err != nil || !ok {
		t.Fatalf("claim due: ok=%v err=%v", ok, err)
	}
	if due.EventID != rec.EventID || due.Status != delivery.StatusInFlight {
		t.Fatalf("unexpected due record: %+v", due)
	}
}

type fakeRedis struct {
	mu    sync.Mutex
	kv    map[string]string
	sets  map[string]map[string]struct{}
	zsets map[string]map[string]float64
}

func startFakeRedis(t *testing.T) (string, func()) {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("listen: %v", err)
	}
	store := &fakeRedis{
		kv:    map[string]string{},
		sets:  map[string]map[string]struct{}{},
		zsets: map[string]map[string]float64{},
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
		for _, arg := range args[3:] {
			if strings.EqualFold(arg, "NX") {
				nx = true
			}
		}
		if nx {
			if _, exists := f.kv[key]; exists {
				return "$-1\r\n"
			}
		}
		f.kv[key] = val
		return "+OK\r\n"
	case "DEL":
		delete(f.kv, args[1])
		return ":1\r\n"
	case "ZADD":
		score, _ := strconv.ParseFloat(args[2], 64)
		if f.zsets[args[1]] == nil {
			f.zsets[args[1]] = map[string]float64{}
		}
		f.zsets[args[1]][args[3]] = score
		return ":1\r\n"
	case "ZREM":
		if f.zsets[args[1]] != nil {
			delete(f.zsets[args[1]], args[2])
		}
		return ":1\r\n"
	case "ZRANGEBYSCORE":
		max, _ := strconv.ParseFloat(args[3], 64)
		var members []string
		for member, score := range f.zsets[args[1]] {
			if score <= max {
				members = append(members, member)
			}
		}
		var b strings.Builder
		b.WriteString("*")
		b.WriteString(strconv.Itoa(len(members)))
		b.WriteString("\r\n")
		for _, member := range members {
			b.WriteString(bulk(member))
		}
		return b.String()
	case "SADD":
		if f.sets[args[1]] == nil {
			f.sets[args[1]] = map[string]struct{}{}
		}
		f.sets[args[1]][args[2]] = struct{}{}
		return ":1\r\n"
	case "SREM":
		if f.sets[args[1]] != nil {
			delete(f.sets[args[1]], args[2])
		}
		return ":1\r\n"
	case "SMEMBERS":
		var b strings.Builder
		b.WriteString("*")
		b.WriteString(strconv.Itoa(len(f.sets[args[1]])))
		b.WriteString("\r\n")
		for member := range f.sets[args[1]] {
			b.WriteString(bulk(member))
		}
		return b.String()
	default:
		return "-ERR unknown\r\n"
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
