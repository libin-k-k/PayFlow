package scoring

import (
	"fmt"
	"log/slog"
	"strings"
	"sync"
	"time"
)

type Decision string

const (
	DecisionApprove      Decision = "approve"
	DecisionManualReview Decision = "manual_review"
	DecisionReject       Decision = "reject"
)

type EvaluationRequest struct {
	MerchantID    string `json:"merchant_id"`
	AmountMinor   int64  `json:"amount_minor"`
	Currency      string `json:"currency"`
	IPAddress     string `json:"ip_address"`
	CustomerEmail string `json:"customer_email,omitempty"`
	RequestID     string `json:"request_id,omitempty"`
	CorrelationID string `json:"correlation_id,omitempty"`
}

type TriggeredRule struct {
	Code   string `json:"code"`
	Weight int    `json:"weight"`
	Detail string `json:"detail"`
}

type EvaluationResponse struct {
	Decision    Decision        `json:"decision"`
	Score       int             `json:"score"`
	Reasons     []TriggeredRule `json:"reasons"`
	EvaluatedAt time.Time       `json:"evaluated_at"`
}

type Evaluator struct {
	mu              sync.Mutex
	ipHits          map[string][]time.Time
	fingerprints    map[string]time.Time
	velocityWindow  time.Duration
	velocityLimit   int
	duplicateWindow time.Duration
	now             func() time.Time
}

func NewEvaluator() *Evaluator {
	return &Evaluator{
		ipHits:          make(map[string][]time.Time),
		fingerprints:    make(map[string]time.Time),
		velocityWindow:  60 * time.Second,
		velocityLimit:   5,
		duplicateWindow: 30 * time.Second,
		now:             time.Now,
	}
}

func (e *Evaluator) Evaluate(req EvaluationRequest) EvaluationResponse {
	started := time.Now()
	now := e.now().UTC()
	score := 0
	reasons := make([]TriggeredRule, 0, 4)

	if req.AmountMinor >= 5000000 {
		score += 40
		reasons = append(reasons, TriggeredRule{
			Code:   "HIGH_AMOUNT",
			Weight: 40,
			Detail: "Transaction amount meets or exceeds high-value threshold (5000000 minor units).",
		})
	} else if req.AmountMinor >= 1000000 {
		score += 20
		reasons = append(reasons, TriggeredRule{
			Code:   "ELEVATED_AMOUNT",
			Weight: 20,
			Detail: "Transaction amount meets or exceeds elevated threshold (1000000 minor units).",
		})
	}

	e.mu.Lock()
	ip := strings.TrimSpace(req.IPAddress)
	if ip == "" {
		score += 15
		reasons = append(reasons, TriggeredRule{
			Code:   "MISSING_CLIENT_IP",
			Weight: 15,
			Detail: "Client IP address was not supplied.",
		})
	} else {
		recent := pruneTimes(e.ipHits[ip], now.Add(-e.velocityWindow))
		recent = append(recent, now)
		e.ipHits[ip] = recent
		if len(recent) > e.velocityLimit {
			score += 45
			reasons = append(reasons, TriggeredRule{
				Code:   "IP_VELOCITY_EXCEEDED",
				Weight: 45,
				Detail: fmt.Sprintf("IP exceeded %d attempts within %s.", e.velocityLimit, e.velocityWindow),
			})
		}
	}

	if req.MerchantID != "" && req.AmountMinor > 0 {
		fp := fmt.Sprintf("%s|%s|%d|%s", req.MerchantID, strings.ToLower(strings.TrimSpace(req.CustomerEmail)), req.AmountMinor, strings.ToUpper(req.Currency))
		if lastSeen, ok := e.fingerprints[fp]; ok && now.Sub(lastSeen) <= e.duplicateWindow {
			score += 35
			reasons = append(reasons, TriggeredRule{
				Code:   "DUPLICATE_FINGERPRINT",
				Weight: 35,
				Detail: "Matching merchant, customer, and amount observed within duplicate detection window.",
			})
		}
		e.fingerprints[fp] = now
	}
	e.mu.Unlock()

	if score > 100 {
		score = 100
	}

	decision := DecisionApprove
	if score >= 70 {
		decision = DecisionReject
	} else if score >= 40 {
		decision = DecisionManualReview
	}

	slog.Info("risk evaluation completed",
		"service", "risk-engine",
		"operation", "evaluate_risk",
		"request_id", req.RequestID,
		"correlation_id", req.CorrelationID,
		"score", score,
		"result", string(decision),
		"duration_ms", time.Since(started).Milliseconds(),
	)

	return EvaluationResponse{
		Decision:    decision,
		Score:       score,
		Reasons:     reasons,
		EvaluatedAt: now,
	}
}

func pruneTimes(times []time.Time, cutoff time.Time) []time.Time {
	out := times[:0]
	for _, t := range times {
		if t.After(cutoff) {
			out = append(out, t)
		}
	}
	return out
}
