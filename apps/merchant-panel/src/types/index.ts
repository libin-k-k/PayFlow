export interface NavItem {
  label: string
  path: string
}

export interface HealthStatus {
  service: string
  status: string
  timestamp?: string
}
