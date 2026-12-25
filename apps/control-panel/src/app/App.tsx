import type { ReactNode } from 'react'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { ProtectedRoute } from '../components/ProtectedRoute'
import { AuthProvider } from '../providers/AuthProvider'
import { AdminLayout } from '../layouts/AdminLayout'
import { AuditLogsPage } from '../modules/audit-logs/AuditLogsPage'
import { LoginPage } from '../modules/auth/LoginPage'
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

/**
 * Wraps a screen so that it needs a signed-in operator, and optionally a permission.
 * Permissions here must match the server-side route middleware.
 */
function guarded(element: ReactNode, permission?: string) {
  return <ProtectedRoute permission={permission}>{element}</ProtectedRoute>
}

export function App() {
  return (
    <BrowserRouter>
      <AuthProvider>
        <Routes>
          <Route path="login" element={<LoginPage />} />
          <Route element={<ProtectedRoute><AdminLayout /></ProtectedRoute>}>
            <Route index element={<DashboardPage />} />
            <Route path="merchants" element={guarded(<MerchantsPage />, 'platform.merchants.view')} />
            <Route path="kyc" element={guarded(<KycPage />, 'platform.kyc.view')} />
            <Route path="transactions" element={guarded(<TransactionsPage />, 'platform.payments.view')} />
            <Route path="providers" element={guarded(<ProvidersPage />, 'platform.providers.view')} />
            <Route path="routing" element={guarded(<RoutingPage />, 'platform.providers.view')} />
            <Route path="risk" element={guarded(<RiskPage />, 'platform.risk.evaluate')} />
            <Route path="settlements" element={guarded(<SettlementsPage />, 'platform.settlements.view')} />
            <Route path="reconciliation" element={guarded(<ReconciliationPage />, 'platform.reconciliation.view')} />
            <Route path="disputes" element={guarded(<DisputesPage />, 'platform.disputes.view')} />
            <Route path="webhooks" element={guarded(<WebhooksPage />, 'platform.webhooks.view')} />
            <Route path="system-health" element={guarded(<SystemHealthPage />, 'platform.providers.view')} />
            <Route path="audit-logs" element={guarded(<AuditLogsPage />, 'platform.audit.view')} />
            <Route path="*" element={<Navigate to="/" replace />} />
          </Route>
        </Routes>
      </AuthProvider>
    </BrowserRouter>
  )
}
