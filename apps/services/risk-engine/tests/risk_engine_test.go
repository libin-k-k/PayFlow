package tests

import (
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
