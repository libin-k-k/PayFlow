import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { AdminLayout } from '../layouts/AdminLayout'
import { AuditLogsPage } from '../modules/audit-logs/AuditLogsPage'
import { DashboardPage } from '../modules/dashboard/DashboardPage'
import { DisputesPage } from '../modules/disputes/DisputesPage'
import { KycPage } from '../modules/kyc/KycPage'
import { MerchantsPage } from '../modules/merchants/MerchantsPage'
import { ProvidersPage } from '../modules/providers/ProvidersPage'
import { ReconciliationPage } from '../modules/reconciliation/ReconciliationPage'
import { RiskPage } from '../modules/risk/RiskPage'
import { RoutingPage } from '../modules/routing/RoutingPage'
import { SettlementsPage } from '../modules/settlements/SettlementsPage'
import { SystemHealthPage } from '../modules/system-health/SystemHealthPage'
import { TransactionsPage } from '../modules/transactions/TransactionsPage'
import { WebhooksPage } from '../modules/webhooks/WebhooksPage'

export function App() {
  return (
    <BrowserRouter>
      <Routes>
        <Route element={<AdminLayout />}>
          <Route index element={<DashboardPage />} />
          <Route path="merchants" element={<MerchantsPage />} />
          <Route path="kyc" element={<KycPage />} />
          <Route path="transactions" element={<TransactionsPage />} />
          <Route path="providers" element={<ProvidersPage />} />
          <Route path="routing" element={<RoutingPage />} />
          <Route path="risk" element={<RiskPage />} />
          <Route path="settlements" element={<SettlementsPage />} />
          <Route path="reconciliation" element={<ReconciliationPage />} />
          <Route path="disputes" element={<DisputesPage />} />
          <Route path="webhooks" element={<WebhooksPage />} />
          <Route path="system-health" element={<SystemHealthPage />} />
          <Route path="audit-logs" element={<AuditLogsPage />} />
          <Route path="*" element={<Navigate to="/" replace />} />
        </Route>
      </Routes>
    </BrowserRouter>
  )
}
