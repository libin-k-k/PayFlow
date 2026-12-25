export interface AdminSessionState {
  operatorId: string | null
  role: 'super_admin' | 'risk_ops' | 'finance_ops' | 'support'
}

export const initialAdminSessionState: AdminSessionState = {
  operatorId: null,
  role: 'super_admin',
}
