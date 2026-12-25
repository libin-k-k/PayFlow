package tests

import (
	"bytes"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strconv"
	"testing"

	"github.com/payflow/risk-engine/internal/scoring"
)

func TestExplainableRiskScoringAndDecisions(t *testing.T) {
	eval := scoring.NewEvaluator()

	// 1. Normal low-risk transaction -> approve.
	low := eval.Evaluate(scoring.EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   25000,
		Currency:      "INR",
		IPAddress:     "203.0.113.10",
		CustomerEmail: "ok@example.com",
	})
	if low.Decision != scoring.DecisionApprove || low.Score != 0 {
		t.Fatalf("expected approve with score 0, got %+v", low)
	}

	// 2. High-value transaction -> manual_review with HIGH_AMOUNT reason.
	high := eval.Evaluate(scoring.EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   5500000,
		Currency:      "INR",
		IPAddress:     "203.0.113.11",
		CustomerEmail: "vip@example.com",
	})
	if high.Decision != scoring.DecisionManualReview || high.Score < 40 {
		t.Fatalf("expected manual_review, got %+v", high)
	}

	// 3. Immediate duplicate of high-value transaction -> reject (40 + 35 = 75).
	dup := eval.Evaluate(scoring.EvaluationRequest{
		MerchantID:    "mch_01",
		AmountMinor:   5500000,
		Currency:      "INR",
		IPAddress:     "203.0.113.12",
		CustomerEmail: "vip@example.com",
	})
	if dup.Decision != scoring.DecisionReject || dup.Score < 70 {
		t.Fatalf("expected reject on duplicate high-value attempt, got %+v", dup)
	}
}

func TestIPVelocityRuleTriggersManualReviewOrReject(t *testing.T) {
	eval := scoring.NewEvaluator()

	var last scoring.EvaluationResponse
	for i := 0; i < 6; i++ {
		last = eval.Evaluate(scoring.EvaluationRequest{
			MerchantID:  "mch_02",
			AmountMinor: 10000 + int64(i),
			Currency:    "INR",
			IPAddress:   "198.51.100.99",
		})
	}

	if last.Decision != scoring.DecisionManualReview {
		t.Fatalf("expected manual_review on velocity breach, got %+v", last)
	}
	foundVelocity := false
	for _, r := range last.Reasons {
		if r.Code == "IP_VELOCITY_EXCEEDED" {
			foundVelocity = true
		}
	}
	if !foundVelocity {
		t.Fatalf("expected IP_VELOCITY_EXCEEDED in reasons, got %+v", last.Reasons)
	}
}

func TestEvaluateIgnoresSpoofedForwardedHeaders(t *testing.T) {
	h := securedRiskHandler(t)
	body, _ := json.Marshal(map[string]any{
		"merchant_id":  "mch_02",
		"amount_minor": 10000,
		"currency":     "INR",
		"ip_address":   "198.51.100.40",
	})

	var last scoring.EvaluationResponse
	for i := 0; i < 6; i++ {
		req := signedEvaluateRequest(t, "laravel-core", testCoreSecret, body)
		req.Header.Set("X-Forwarded-For", "203.0.113."+strconv.Itoa(i+1))
		req.Header.Set("X-Real-IP", "192.0.2.10")
		rec := httptest.NewRecorder()
		h.ServeHTTP(rec, req)
		if rec.Code != http.StatusOK {
			t.Fatalf("expected 200, got %d: %s", rec.Code, rec.Body.String())
		}
		if err := json.Unmarshal(rec.Body.Bytes(), &last); err != nil {
			t.Fatalf("decode: %v", err)
		}
	}

	found := false
	for _, reason := range last.Reasons {
		if reason.Code == "IP_VELOCITY_EXCEEDED" {
			found = true
		}
	}
	if !found {
		t.Fatalf("spoofed forwarded headers must not split the body IP velocity bucket, got %+v", last)
	}
}

func TestEvaluateRejectsMissingCurrency(t *testing.T) {
	h := securedRiskHandler(t)
	body := []byte(`{"merchant_id":"mch_01","amount_minor":10000,"ip_address":"203.0.113.10"}`)
	req := signedEvaluateRequest(t, "laravel-core", testCoreSecret, body)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusUnprocessableEntity {
		t.Fatalf("expected 422 for missing currency, got %d", rec.Code)
	}
	if bytes.Contains(rec.Body.Bytes(), []byte("mch_01")) {
		t.Fatalf("validation error must stay generic: %s", rec.Body.String())
	}
}
