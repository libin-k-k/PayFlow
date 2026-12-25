export interface NavItem {
  label: string
  path: string
}

export interface ServiceHealth {
  service: string
  status: string
  timestamp?: string
}
