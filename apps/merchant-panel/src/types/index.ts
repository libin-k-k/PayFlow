export interface NavItem {
  label: string
  path: string
}

export interface HealthStatus {
  service: string
  status: string
  timestamp: string
}

export interface ApiEnvelope<T> {
  success: boolean
  data?: T
  error?: {
    code: string
    message: string
  }
  meta?: {
    request_id?: string
  }
}

export interface MerchantProfile {
  id: string
  code: string
  business_name: string
  legal_name?: string
  email?: string
  currency: string
  status: string
  kyc_status: string
  settlement_cycle: string
  updated_at?: string | null
}

export interface AuthUser {
  id: number
  name: string
  email: string
  role?: string
}

export interface LoginPayload {
  token: string
  user: AuthUser
  merchant: MerchantProfile
}

export interface PaymentRecord {
  id: string
  payment_reference: string
  order_id: string
  merchant_order_id: string | null
  customer_email: string | null
  description: string | null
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

export interface DashboardData {
  currency: string
  metrics: {
    gross_volume_minor: number
    captured_payments_count: number
    total_payments_count: number
    pending_settlement_minor: number
    success_rate_bps: number
  }
  recent_payments: PaymentRecord[]
}

export interface OrderRecord {
  id: string
  merchant_order_id: string
  amount_minor: number
  currency: string
  status: string
  customer_email: string | null
  description: string | null
  created_at: string | null
}

export interface SettlementRecord {
  id: string
  batch_reference: string
  gross_amount_minor: number
  fee_amount_minor: number
  net_amount_minor: number
  currency: string
  status: string
  payout_reference: string | null
  settled_at: string | null
  created_at: string | null
}

export interface ApiKeyRecord {
  id: string
  name: string
  mode: string
  key_prefix: string
  status: string
  last_used_at: string | null
  revoked_at: string | null
  created_at: string | null
}

export interface CreatedApiKeyRecord {
  id: string
  name: string
  mode: string
  key_prefix: string
  secret_key: string
  status: string
  created_at: string | null
}

export interface RefundRecord {
  id: string
  payment_id: string
  refund_reference: string
  amount_minor: number
  currency: string
  status: string
  reason: string | null
  processed_at: string | null
  created_at: string | null
}

export interface DisputeRecord {
  id: string
  payment_id: string
  dispute_reference: string
  amount_minor: number
  currency: string
  reason: string
  status: string
  evidence_notes: string | null
  resolved_at: string | null
  created_at: string | null
}

export interface LedgerBalance {
  currency: string
  credits_minor: number
  debits_minor: number
  available_balance_minor: number
}

export interface LedgerEntryRecord {
  id: string
  ledger_transaction_id: string
  account_code: string | null
  account_name: string | null
  direction: string
  amount_minor: number
  currency: string
  reference_type: string | null
  reference_id: string | null
  description: string | null
  created_at: string | null
}

export interface ReconciliationRunRecord {
  id: string
  provider_name: string
  matched_count: number
  mismatched_count: number
  missing_in_provider_count: number
  missing_in_payflow_count: number
  status: string
  executed_at: string | null
}

export interface WebhookEndpointRecord {
  id: string
  url: string
  status: string
  secret_configured: boolean
  updated_at: string | null
  secret?: string
}
