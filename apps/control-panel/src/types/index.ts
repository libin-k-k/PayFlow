export interface NavItem {
  label: string
  path: string
  permission?: string
}

export interface ServiceHealth {
  service: string
  status: string
  timestamp?: string
}

export interface SystemHealthEntry {
  service: string
  status: 'ONLINE' | 'OFFLINE'
  checked_at: string
}

export interface SystemHealthResponse {
  services: SystemHealthEntry[]
}

export interface ProviderStatusResponse {
  service: string
  providers: Record<string, string>
}

export interface DeadLetterItem {
  event: {
    event_id: string
    merchant_id: string
    event_type: string
    target_url: string
  }
  attempts: number
  http_status?: number
  last_error: string
  dead_at: string
  replay_count: number
}

export interface ReplayResult {
  event_id: string
  outcome: string
  attempts?: number
  http_status?: number
  last_error?: string
}

export interface RiskEvaluation {
  decision: string
  score: number
  reasons: Array<{
    code: string
    weight: number
    detail: string
  }>
  evaluated_at: string
}

export interface AdminUser {
  id: number | string
  name: string
  email: string
  role: string
  roles: string[]
  permissions: string[]
  is_super_admin: boolean
}

export interface LoginPayload {
  token: string
  token_type: string
  user: AdminUser
  merchant: null | Record<string, unknown>
}

export interface PaginationMeta {
  current_page: number
  per_page: number
  total: number
  last_page: number
}

export interface Paginated<T> {
  items: T[]
  pagination: PaginationMeta
}

export interface MerchantRecord {
  id: string
  code: string
  business_name: string
  status: string
  kyc_status: string
  currency: string
  settlement_cycle: string
  created_at: string | null
}

export interface PaymentRecord {
  id: string
  merchant_id: string
  order_id: string
  payment_reference: string
  amount_minor: number
  fee_minor: number
  currency: string
  status: string
  payment_method: string
  provider_name: string
  provider_reference: string | null
  captured_at: string | null
  created_at: string | null
}

export interface AuditLogRecord {
  id: string
  merchant_id: string | null
  actor_user_id: string | number | null
  action: string
  resource_type: string | null
  resource_id: string | null
  metadata: Record<string, unknown> | null
  request_id: string | null
  created_at: string | null
}
