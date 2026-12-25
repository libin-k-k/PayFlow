package scoring

import (
	"strings"
	"sync"
	"testing"
	"time"
)

func TestFingerprintKeysDoNotContainEmail(t *testing.T) {
	eval := NewEvaluator()
	email := "vip.customer@example.com"
	eval.Evaluate(EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   15000,
		Currency:      "INR",
		IPAddress:     "203.0.113.10",
		CustomerEmail: email,
	})

	keys := eval.fingerprintKeys()
	if len(keys) != 1 {
		t.Fatalf("expected 1 fingerprint, got %d", len(keys))
	}
	if strings.Contains(keys[0], email) || strings.Contains(strings.ToLower(keys[0]), "example.com") {
		t.Fatalf("fingerprint key leaked email material: %s", keys[0])
	}
	if len(keys[0]) != 64 {
		t.Fatalf("expected hex HMAC key, got %q", keys[0])
	}
}

func TestCanonicalEmailCaseStillDetectsDuplicate(t *testing.T) {
	eval := NewEvaluator()
	first := eval.Evaluate(EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   5500000,
		Currency:      "inr",
		IPAddress:     "203.0.113.11",
		CustomerEmail: "VIP@Example.COM",
	})
	second := eval.Evaluate(EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   5500000,
		Currency:      "INR",
		IPAddress:     "203.0.113.12",
		CustomerEmail: " vip@example.com ",
	})
	if first.Decision != DecisionManualReview {
		t.Fatalf("expected first high-value attempt to be manual_review, got %+v", first)
	}
	if second.Decision != DecisionReject {
		t.Fatalf("expected canonical duplicate to reject, got %+v", second)
	}
}

func TestInvalidIPIsRejectedFromVelocityMap(t *testing.T) {
	eval := NewEvaluator()
	res := eval.Evaluate(EvaluationRequest{
		MerchantID:  "mch_01",
		AmountMinor: 10000,
		Currency:    "INR",
		IPAddress:   "not-an-ip",
	})
	found := false
	for _, reason := range res.Reasons {
		if reason.Code == "INVALID_CLIENT_IP" {
			found = true
		}
	}
	if !found {
		t.Fatalf("expected INVALID_CLIENT_IP, got %+v", res.Reasons)
	}
	ips, _ := eval.entryCounts()
	if ips != 0 {
		t.Fatalf("invalid IP must not be stored, got %d entries", ips)
	}
}

func TestMappedIPv6SharesVelocityWithIPv4(t *testing.T) {
	eval := NewEvaluatorWithConfig(Config{VelocityLimit: 1})
	eval.Evaluate(EvaluationRequest{
		MerchantID:  "mch_01",
		AmountMinor: 10000,
		Currency:    "INR",
		IPAddress:   "203.0.113.50",
	})
	res := eval.Evaluate(EvaluationRequest{
		MerchantID:  "mch_01",
		AmountMinor: 10001,
		Currency:    "INR",
		IPAddress:   "::ffff:203.0.113.50",
	})
	found := false
	for _, reason := range res.Reasons {
		if reason.Code == "IP_VELOCITY_EXCEEDED" {
			found = true
		}
	}
	if !found {
		t.Fatalf("mapped IPv6 must share the IPv4 velocity bucket, got %+v", res.Reasons)
	}
}

func TestExpiredEntriesAreEvicted(t *testing.T) {
	eval := NewEvaluatorWithConfig(Config{
		VelocityWindow:  time.Second,
		DuplicateWindow: time.Second,
	})
	now := time.Unix(1_700_000_000, 0).UTC()
	eval.now = func() time.Time { return now }

	eval.Evaluate(EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   10000,
		Currency:      "INR",
		IPAddress:     "198.51.100.10",
		CustomerEmail: "a@example.com",
	})
	ips, fps := eval.entryCounts()
	if ips != 1 || fps != 1 {
		t.Fatalf("expected stored entries, got ips=%d fps=%d", ips, fps)
	}

	now = now.Add(2 * time.Second)
	eval.Evaluate(EvaluationRequest{
		MerchantID:  "mch_02",
		AmountMinor: 10000,
		Currency:    "INR",
		IPAddress:   "198.51.100.11",
	})
	ips, fps = eval.entryCounts()
	if ips != 1 || fps != 1 {
		t.Fatalf("expired entries must be evicted and replaced, got ips=%d fps=%d", ips, fps)
	}
	if _, ok := eval.ipHits["198.51.100.10"]; ok {
		t.Fatal("expired IP entry must be removed")
	}
}

func TestMemoryCapsEvictOldestEntries(t *testing.T) {
	eval := NewEvaluatorWithConfig(Config{
		MaxIPEntries:    2,
		MaxFingerprints: 2,
	})
	now := time.Unix(1_700_000_000, 0).UTC()
	eval.now = func() time.Time { return now }

	for i, ip := range []string{"198.51.100.1", "198.51.100.2", "198.51.100.3"} {
		now = now.Add(time.Millisecond)
		eval.Evaluate(EvaluationRequest{
			MerchantID:    "mch_01",
			AmountMinor:   10000 + int64(i),
			Currency:      "INR",
			IPAddress:     ip,
			CustomerEmail: "user" + ip + "@example.com",
		})
	}
	ips, fps := eval.entryCounts()
	if ips != 2 || fps != 2 {
		t.Fatalf("caps must bound memory, got ips=%d fps=%d", ips, fps)
	}
}

func TestPreviousFingerprintSecretStillDetectsDuplicate(t *testing.T) {
	oldSecret := "old-risk-fingerprint-secret-value-32b"
	newSecret := "new-risk-fingerprint-secret-value-32b"
	req := EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   5500000,
		Currency:      "INR",
		IPAddress:     "203.0.113.20",
		CustomerEmail: "rotate@example.com",
	}

	previous := NewEvaluatorWithConfig(Config{FingerprintSecret: oldSecret})
	previous.Evaluate(req)

	rotated := NewEvaluatorWithConfig(Config{
		FingerprintSecret:   newSecret,
		PreviousFingerprint: oldSecret,
	})
	// Seed the rotated evaluator with the fingerprint written under the old key.
	canonical := canonicalFingerprint(req)
	rotated.fingerprints[fingerprintKey([]byte(oldSecret), canonical)] = fingerprintRecord{seenAt: time.Now().UTC()}

	res := rotated.Evaluate(req)
	found := false
	for _, reason := range res.Reasons {
		if reason.Code == "DUPLICATE_FINGERPRINT" {
			found = true
		}
	}
	if !found {
		t.Fatalf("rotation window must still detect the previous fingerprint, got %+v", res.Reasons)
	}
}

func TestAmountBoundaries(t *testing.T) {
	eval := NewEvaluator()
	below := eval.Evaluate(EvaluationRequest{
		MerchantID:  "mch_01",
		AmountMinor: 999999,
		Currency:    "INR",
		IPAddress:   "203.0.113.30",
	})
	if below.Score != 0 {
		t.Fatalf("amount below elevated threshold must score 0, got %+v", below)
	}

	elevated := eval.Evaluate(EvaluationRequest{
		MerchantID:  "mch_01",
		AmountMinor: 1000000,
		Currency:    "INR",
		IPAddress:   "203.0.113.31",
	})
	if elevated.Score != 20 {
		t.Fatalf("elevated boundary must score 20, got %+v", elevated)
	}

	high := eval.Evaluate(EvaluationRequest{
		MerchantID:  "mch_01",
		AmountMinor: 5000000,
		Currency:    "INR",
		IPAddress:   "203.0.113.32",
	})
	if high.Score != 40 {
		t.Fatalf("high-value boundary must score 40, got %+v", high)
	}
}

func TestConcurrentEvaluateIsRaceFree(t *testing.T) {
	eval := NewEvaluatorWithConfig(Config{MaxIPEntries: 50, MaxFingerprints: 50})
	var wg sync.WaitGroup
	for i := 0; i < 40; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			eval.Evaluate(EvaluationRequest{
				MerchantID:    "mch_01",
				AmountMinor:   10000 + int64(i),
				Currency:      "INR",
				IPAddress:     "198.51.100.77",
				CustomerEmail: "race@example.com",
			})
		}(i)
	}
	wg.Wait()
	ips, fps := eval.entryCounts()
	if ips == 0 || fps == 0 {
		t.Fatal("expected concurrent evaluations to record state")
	}
}

func TestLoadConfigRejectsPlaceholderSecret(t *testing.T) {
	_, err := LoadConfig(func(key string) string {
		if key == "RISK_FINGERPRINT_SECRET" {
			return "change-me-run-openssl-rand-hex-32"
		}
		return ""
	})
	if err == nil {
		t.Fatal("placeholder fingerprint secret must be rejected")
	}
}
