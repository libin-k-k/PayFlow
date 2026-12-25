#!/usr/bin/env bash
set -euo pipefail

ORCH_URL="${ORCH_BASE_URL:-http://localhost:8081}"
RISK_URL="${RISK_BASE_URL:-http://localhost:8083}"

echo "== 1. Timeout Injection -> UNKNOWN -> Status Inquiry Recovery =="
TIMEOUT_RES=$(curl -sS -X POST "${ORCH_URL}/v1/payments/process" \
  -H "Content-Type: application/json" \
  -d '{"id":"pay_fi_timeout_1","merchant_id":"mch_fi","order_id":"ord_fi_1","amount_minor":25000,"currency":"INR","payment_method":"UPI","simulate_outcome":"timeout"}')
echo "Timeout response: ${TIMEOUT_RES}"

echo "== 2. Provider Status Inquiry =="
INQUIRY_RES=$(curl -sS -X POST "${ORCH_URL}/v1/payments/inquire" \
  -H "Content-Type: application/json" \
  -d '{"payment_id":"pay_fi_timeout_1","provider":"razorpay_sim","provider_reference":"razorpay_sim_ref_pay_fi_timeout_1"}')
echo "Inquiry response: ${INQUIRY_RES}"

echo "== 3. Risk Engine High-Value + Duplicate Injection =="
curl -sS -X POST "${RISK_URL}/v1/evaluate" \
  -H "Content-Type: application/json" \
  -d '{"merchant_id":"mch_fi","amount_minor":6000000,"currency":"INR","ip_address":"203.0.113.55","customer_email":"fi@example.com"}'
echo ""
curl -sS -X POST "${RISK_URL}/v1/evaluate" \
  -H "Content-Type: application/json" \
  -d '{"merchant_id":"mch_fi","amount_minor":6000000,"currency":"INR","ip_address":"203.0.113.55","customer_email":"fi@example.com"}'
echo ""
echo "Failure injection checks completed."
