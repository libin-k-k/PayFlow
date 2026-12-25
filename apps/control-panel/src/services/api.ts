import type {
  AdminUser,
  AuditLogRecord,
  DeadLetterItem,
  DisputeRecord,
  LoginPayload,
  MerchantRecord,
  Paginated,
  PaymentRecord,
  ProviderStatusResponse,
  ReconciliationRunRecord,
  ReplayResult,
  RiskEvaluation,
  RoutingPlanResponse,
  ServiceHealth,
  SettlementRecord,
  SystemHealthResponse,
} from '../types'

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? 'http://localhost:8000/api/v1'
const TOKEN_STORAGE_KEY = 'payflow_admin_token'
const UNAUTHORIZED_EVENT = 'payflow:admin-unauthorized'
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

/**
 * Subscribes to the event raised when an authenticated request is rejected
 * with 401. Returns an unsubscribe function.
 */
export function onUnauthorized(handler: () => void): () => void {
  window.addEventListener(UNAUTHORIZED_EVENT, handler)
  return () => window.removeEventListener(UNAUTHORIZED_EVENT, handler)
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

interface Envelope<T> {
  success: boolean
  data?: T
  error?: { code: string; message: string }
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
    const response = await fetch(`${API_BASE_URL}${path}`, { ...timed.init, headers })
    const payload = (await response.json().catch(() => null)) as Envelope<T> | null

    if (!response.ok || !payload?.success || payload.data === undefined) {
      if (response.status === 401 && withAuth) {
        clearStoredToken()
        window.dispatchEvent(new Event(UNAUTHORIZED_EVENT))
      }

      throw new ApiError(
        payload?.error?.message ?? `Request failed with status ${response.status}`,
        response.status,
        payload?.error?.code ?? 'REQUEST_FAILED',
      )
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

function postJson<T>(path: string, body?: unknown): Promise<T> {
  return requestJson<T>(path, {
    method: 'POST',
    body: body === undefined ? undefined : JSON.stringify(body),
  })
}

function queryString(params: Record<string, string | number | undefined>): string {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== '') {
      search.set(key, String(value))
    }
  }
  const encoded = search.toString()
  return encoded === '' ? '' : `?${encoded}`
}

export function login(email: string, password: string): Promise<LoginPayload> {
  return requestJson<LoginPayload>(
    '/auth/login',
    { method: 'POST', body: JSON.stringify({ email, password }) },
    false,
  )
}

export async function fetchCurrentUser(): Promise<AdminUser> {
  const data = await requestJson<{ user: AdminUser }>('/auth/me')
  return data.user
}

export async function logoutRequest(): Promise<void> {
  await postJson<{ logged_out: boolean }>('/auth/logout')
}

export async function fetchCoreHealth(): Promise<ServiceHealth> {
  const timed = withTimeout({})
  try {
    const response = await fetch(`${API_BASE_URL}/health`, {
      ...timed.init,
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) {
      throw new ApiError(`Health check failed with status ${response.status}`, response.status, 'HEALTH_FAILED')
    }
    return response.json() as Promise<ServiceHealth>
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

export function fetchSystemHealth(): Promise<SystemHealthResponse> {
  return requestJson<SystemHealthResponse>('/admin/system-health')
}

export function fetchProviderStatus(): Promise<ProviderStatusResponse> {
  return requestJson<ProviderStatusResponse>('/admin/providers/status')
}

export function fetchRoutingPlan(): Promise<RoutingPlanResponse> {
  return requestJson<RoutingPlanResponse>('/admin/providers/routing')
}

export async function fetchWebhookDlq(): Promise<{ items: DeadLetterItem[] }> {
  return requestJson<{ items: DeadLetterItem[] }>('/admin/webhooks/dlq')
}

export function replayWebhookEvent(eventId: string): Promise<ReplayResult> {
  return postJson<ReplayResult>(`/admin/webhooks/dlq/${encodeURIComponent(eventId)}/replay`)
}

export function evaluateRisk(payload: {
  merchant_id: string
  amount_minor: number
  currency: string
  ip_address: string
  customer_email?: string
}): Promise<RiskEvaluation> {
  return postJson<RiskEvaluation>('/admin/risk/evaluate', payload)
}

export function fetchMerchants(params: {
  status?: string
  page?: number
  per_page?: number
  signal?: AbortSignal
} = {}): Promise<Paginated<MerchantRecord>> {
  return requestJson<Paginated<MerchantRecord>>(
    `/admin/merchants${queryString({
      status: params.status,
      page: params.page,
      per_page: params.per_page,
    })}`,
    { signal: params.signal },
  )
}

export function updateMerchantStatus(
  merchantId: string,
  payload: { status: 'ACTIVE' | 'SUSPENDED'; reason: string },
): Promise<MerchantRecord> {
  return requestJson<MerchantRecord>(`/admin/merchants/${encodeURIComponent(merchantId)}/status`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })
}

export function fetchPayments(params: {
  status?: string
  merchant_id?: string
  page?: number
  per_page?: number
  signal?: AbortSignal
} = {}): Promise<Paginated<PaymentRecord>> {
  return requestJson<Paginated<PaymentRecord>>(
    `/admin/payments${queryString({
      status: params.status,
      merchant_id: params.merchant_id,
      page: params.page,
      per_page: params.per_page,
    })}`,
    { signal: params.signal },
  )
}

export function fetchKycMerchants(params: {
  kyc_status?: string
  page?: number
  per_page?: number
  signal?: AbortSignal
} = {}): Promise<Paginated<MerchantRecord>> {
  return requestJson<Paginated<MerchantRecord>>(
    `/admin/kyc${queryString({
      kyc_status: params.kyc_status,
      page: params.page,
      per_page: params.per_page,
    })}`,
    { signal: params.signal },
  )
}

export function updateMerchantKyc(
  merchantId: string,
  payload: { kyc_status: 'PENDING' | 'UNDER_REVIEW' | 'VERIFIED' | 'REJECTED'; reason: string },
): Promise<MerchantRecord> {
  return requestJson<MerchantRecord>(`/admin/merchants/${encodeURIComponent(merchantId)}/kyc`, {
    method: 'PATCH',
    body: JSON.stringify(payload),
  })
}

export function fetchSettlements(params: {
  status?: string
  merchant_id?: string
  page?: number
  per_page?: number
  signal?: AbortSignal
} = {}): Promise<Paginated<SettlementRecord>> {
  return requestJson<Paginated<SettlementRecord>>(
    `/admin/settlements${queryString({
      status: params.status,
      merchant_id: params.merchant_id,
      page: params.page,
      per_page: params.per_page,
    })}`,
    { signal: params.signal },
  )
}

export function fetchReconciliationRuns(params: {
  status?: string
  merchant_id?: string
  page?: number
  per_page?: number
  signal?: AbortSignal
} = {}): Promise<Paginated<ReconciliationRunRecord>> {
  return requestJson<Paginated<ReconciliationRunRecord>>(
    `/admin/reconciliation/runs${queryString({
      status: params.status,
      merchant_id: params.merchant_id,
      page: params.page,
      per_page: params.per_page,
    })}`,
    { signal: params.signal },
  )
}

export function fetchDisputes(params: {
  status?: string
  merchant_id?: string
  page?: number
  per_page?: number
  signal?: AbortSignal
} = {}): Promise<Paginated<DisputeRecord>> {
  return requestJson<Paginated<DisputeRecord>>(
    `/admin/disputes${queryString({
      status: params.status,
      merchant_id: params.merchant_id,
      page: params.page,
      per_page: params.per_page,
    })}`,
    { signal: params.signal },
  )
}

export function resolveDispute(
  disputeId: string,
  payload: { status: 'UNDER_REVIEW' | 'WON' | 'LOST'; evidence_notes?: string },
): Promise<DisputeRecord> {
  return postJson<DisputeRecord>(`/admin/disputes/${encodeURIComponent(disputeId)}/resolve`, payload)
}

export function fetchAuditLogs(params: {
  action?: string
  merchant_id?: string
  page?: number
  per_page?: number
  signal?: AbortSignal
} = {}): Promise<Paginated<AuditLogRecord>> {
  return requestJson<Paginated<AuditLogRecord>>(
    `/admin/audit-logs${queryString({
      action: params.action,
      merchant_id: params.merchant_id,
      page: params.page,
      per_page: params.per_page,
    })}`,
    { signal: params.signal },
  )
}
