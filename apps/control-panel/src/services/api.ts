import type {
  DeadLetterItem,
  ProviderStatusResponse,
  RiskEvaluation,
  ServiceHealth,
} from '../types'

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? 'http://localhost:8000/api/v1'
const ORCHESTRATOR_URL = import.meta.env.VITE_ORCHESTRATOR_URL ?? 'http://localhost:8081'
const WEBHOOK_URL = import.meta.env.VITE_WEBHOOK_URL ?? 'http://localhost:8082'
const RISK_URL = import.meta.env.VITE_RISK_URL ?? 'http://localhost:8083'

async function fetchJson<T>(url: string, init?: RequestInit): Promise<T> {
  const response = await fetch(url, init)
  if (!response.ok) {
    throw new Error(`Request failed with status ${response.status}`)
  }
  return response.json() as Promise<T>
}

export async function fetchCoreHealth(): Promise<ServiceHealth> {
  return fetchJson<ServiceHealth>(`${API_BASE_URL}/health`)
}

export async function fetchOrchestratorHealth(): Promise<ServiceHealth> {
  return fetchJson<ServiceHealth>(`${ORCHESTRATOR_URL}/health`)
}

export async function fetchWebhookHealth(): Promise<ServiceHealth> {
  return fetchJson<ServiceHealth>(`${WEBHOOK_URL}/health`)
}

export async function fetchRiskHealth(): Promise<ServiceHealth> {
  return fetchJson<ServiceHealth>(`${RISK_URL}/health`)
}

export async function fetchProviderStatus(): Promise<ProviderStatusResponse> {
  return fetchJson<ProviderStatusResponse>(`${ORCHESTRATOR_URL}/v1/providers/status`)
}

export async function fetchWebhookDlq(): Promise<{ items: DeadLetterItem[] }> {
  return fetchJson<{ items: DeadLetterItem[] }>(`${WEBHOOK_URL}/v1/webhooks/dlq`)
}

export async function evaluateRisk(payload: {
  merchant_id: string
  amount_minor: number
  currency: string
  ip_address: string
  customer_email?: string
}): Promise<RiskEvaluation> {
  return fetchJson<RiskEvaluation>(`${RISK_URL}/v1/evaluate`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
}
