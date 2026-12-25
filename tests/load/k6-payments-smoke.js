import http from 'k6/http'
import { check, sleep } from 'k6'

const API_BASE = __ENV.API_BASE_URL || 'http://localhost:8000/api/v1'
const ORCH_BASE = __ENV.ORCH_BASE_URL || 'http://localhost:8081'
const RISK_BASE = __ENV.RISK_BASE_URL || 'http://localhost:8083'

export const options = {
  vus: Number(__ENV.VUS || 10),
  duration: __ENV.DURATION || '30s',
  thresholds: {
    http_req_failed: ['rate<0.01'],
    'http_req_duration{type:read}': ['p(95)<200'],
    'http_req_duration{type:write}': ['p(95)<400'],
  },
}

export default function () {
  const healthRes = http.get(`${API_BASE}/health`, { tags: { type: 'read' } })
  check(healthRes, { 'laravel health 200': (r) => r.status === 200 })

  const riskPayload = JSON.stringify({
    merchant_id: 'mch_load_test',
    amount_minor: 15000,
    currency: 'INR',
    ip_address: `198.51.100.${(__VU % 200) + 1}`,
  })
  const riskRes = http.post(`${RISK_BASE}/v1/evaluate`, riskPayload, {
    headers: { 'Content-Type': 'application/json' },
    tags: { type: 'write' },
  })
  check(riskRes, { 'risk evaluate 200': (r) => r.status === 200 })

  const orchPayload = JSON.stringify({
    id: `pay_load_${__VU}_${__ITER}`,
    merchant_id: 'mch_load_test',
    order_id: `ord_load_${__VU}_${__ITER}`,
    amount_minor: 15000,
    currency: 'INR',
    payment_method: 'UPI',
  })
  const orchRes = http.post(`${ORCH_BASE}/v1/payments/process`, orchPayload, {
    headers: { 'Content-Type': 'application/json' },
    tags: { type: 'write' },
  })
  check(orchRes, { 'orchestrator process 200': (r) => r.status === 200 })

  sleep(0.2)
}
