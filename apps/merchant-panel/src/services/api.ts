import type {
  ApiEnvelope,
  ApiKeyRecord,
  AuthUser,
  CreatedApiKeyRecord,
  DashboardData,
  DisputeRecord,
  HealthStatus,
  LedgerBalance,
  LedgerEntryRecord,
  LoginPayload,
  MerchantProfile,
  OrderRecord,
  PaymentRecord,
  ReconciliationRunRecord,
  RefundRecord,
  SettlementRecord,
  WebhookEndpointRecord,
} from '../types'

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? 'http://localhost:8000/api/v1'
const TOKEN_STORAGE_KEY = 'payflow_merchant_token'
const REQUEST_TIMEOUT_MS = 15_000

export function getStoredToken(): string | null {
  return window.localStorage.getItem(TOKEN_STORAGE_KEY)
}

export function setStoredToken(token: string): void {
  window.localStorage.setItem(TOKEN_STORAGE_KEY, token)
}

export function clearStoredToken(): void {
  window.localStorage.removeItem(TOKEN_STORAGE_KEY)
}

export class ApiError extends Error {
  status: number
  code: string

  constructor(message: string, status: number, code = 'API_ERROR') {
    super(message)
    this.status = status
    this.code = code
  }
}

function withTimeout(init: RequestInit): { init: RequestInit; cancel: () => void } {
  const controller = new AbortController()
  const timeoutId = window.setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS)
  const callerSignal = init.signal

  const onCallerAbort = () => controller.abort()
  if (callerSignal) {
    if (callerSignal.aborted) {
      controller.abort()
    } else {
      callerSignal.addEventListener('abort', onCallerAbort)
    }
  }

  return {
    init: { ...init, signal: controller.signal },
    cancel: () => {
      window.clearTimeout(timeoutId)
      callerSignal?.removeEventListener('abort', onCallerAbort)
    },
  }
}

async function requestJson<T>(path: string, init: RequestInit = {}, withAuth = true): Promise<T> {
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')

  if (init.body !== undefined) {
    headers.set('Content-Type', 'application/json')
  }

  if (withAuth) {
    const token = getStoredToken()
    if (token) {
      headers.set('Authorization', `Bearer ${token}`)
    }
  }

  const timed = withTimeout(init)

  try {
    const response = await fetch(`${API_BASE_URL}${path}`, {
      ...timed.init,
      headers,
    })

    const payload = (await response.json().catch(() => null)) as ApiEnvelope<T> | null

    if (!response.ok || !payload?.success || payload.data === undefined) {
      const message = payload?.error?.message ?? `Request failed with status ${response.status}`
      const code = payload?.error?.code ?? 'REQUEST_FAILED'
      throw new ApiError(message, response.status, code)
    }

    return payload.data
  } catch (err) {
    if (err instanceof ApiError) {
      throw err
    }
    if (err instanceof DOMException && err.name === 'AbortError') {
      throw new ApiError('The request timed out or was cancelled.', 0, 'REQUEST_ABORTED')
    }
    throw err
  } finally {
    timed.cancel()
  }
}

export async function fetchApiHealth(): Promise<HealthStatus> {
  const timed = withTimeout({})
  try {
    const response = await fetch(`${API_BASE_URL}/health`, timed.init)
    if (!response.ok) {
      throw new Error(`Health check failed with status ${response.status}`)
    }
    return response.json() as Promise<HealthStatus>
  } catch (err) {
    if (err instanceof DOMException && err.name === 'AbortError') {
      throw new Error('Health check timed out.')
    }
    throw err
  } finally {
    timed.cancel()
  }
}

export async function loginMerchant(email: string, password: string): Promise<LoginPayload> {
  return requestJson<LoginPayload>(
    '/auth/login',
    {
      method: 'POST',
      body: JSON.stringify({ email, password }),
    },
    false,
  )
}

export async function fetchCurrentSession(): Promise<{ user: AuthUser; merchant: MerchantProfile }> {
  return requestJson<{ user: AuthUser; merchant: MerchantProfile }>('/auth/me')
}

export async function logoutMerchant(): Promise<{ logged_out: boolean }> {
  return requestJson<{ logged_out: boolean }>('/auth/logout', { method: 'POST' })
}

export async function fetchDashboard(): Promise<DashboardData> {
  return requestJson<DashboardData>('/merchant/dashboard')
}

export async function fetchPayments(status = 'ALL'): Promise<{ items: PaymentRecord[] }> {
  const query = status && status !== 'ALL' ? `?status=${encodeURIComponent(status)}` : ''
  return requestJson<{ items: PaymentRecord[] }>(`/merchant/payments${query}`)
}

export async function fetchOrders(): Promise<{ items: OrderRecord[] }> {
  return requestJson<{ items: OrderRecord[] }>('/merchant/orders')
}

export async function fetchSettlements(): Promise<{ items: SettlementRecord[] }> {
  return requestJson<{ items: SettlementRecord[] }>('/merchant/settlements')
}

export async function fetchApiKeys(): Promise<{ items: ApiKeyRecord[] }> {
  return requestJson<{ items: ApiKeyRecord[] }>('/merchant/api-keys')
}

export async function createApiKey(
  name: string,
  mode: 'test' | 'live',
): Promise<CreatedApiKeyRecord> {
  return requestJson<CreatedApiKeyRecord>('/merchant/api-keys', {
    method: 'POST',
    body: JSON.stringify({ name, mode }),
  })
}

export async function revokeApiKey(id: string): Promise<ApiKeyRecord> {
  return requestJson<ApiKeyRecord>(`/merchant/api-keys/${encodeURIComponent(id)}/revoke`, {
    method: 'POST',
  })
}

export async function fetchRefunds(): Promise<{ items: RefundRecord[] }> {
  return requestJson<{ items: RefundRecord[] }>('/merchant/refunds')
}

export async function fetchDisputes(): Promise<{ items: DisputeRecord[] }> {
  return requestJson<{ items: DisputeRecord[] }>('/merchant/disputes')
}

export async function fetchLedgerBalance(): Promise<LedgerBalance> {
  return requestJson<LedgerBalance>('/merchant/ledger/balance')
}

export async function fetchLedgerEntries(): Promise<{ items: LedgerEntryRecord[] }> {
  return requestJson<{ items: LedgerEntryRecord[] }>('/merchant/ledger/entries')
}

export async function fetchReconciliationRuns(): Promise<{ items: ReconciliationRunRecord[] }> {
  return requestJson<{ items: ReconciliationRunRecord[] }>('/merchant/reconciliation/runs')
}

export async function fetchMerchantProfile(): Promise<MerchantProfile> {
  return requestJson<MerchantProfile>('/merchant/profile')
}

export async function updateMerchantProfile(payload: {
  business_name: string
  email: string
}): Promise<MerchantProfile> {
  return requestJson<MerchantProfile>('/merchant/profile', {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })
}

export async function fetchWebhookEndpoint(): Promise<WebhookEndpointRecord | null> {
  return requestJson<WebhookEndpointRecord | null>('/merchant/webhook-endpoint')
}

export async function upsertWebhookEndpoint(url: string): Promise<WebhookEndpointRecord> {
  return requestJson<WebhookEndpointRecord>('/merchant/webhook-endpoint', {
    method: 'PUT',
    body: JSON.stringify({ url }),
  })
}

export async function rotateWebhookSecret(): Promise<WebhookEndpointRecord> {
  return requestJson<WebhookEndpointRecord>('/merchant/webhook-endpoint/rotate-secret', {
    method: 'POST',
  })
}
