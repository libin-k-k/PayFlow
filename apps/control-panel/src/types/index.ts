export interface NavItem {
  label: string
  path: string
}

export interface ServiceHealth {
  service: string
  status: string
  timestamp?: string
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
