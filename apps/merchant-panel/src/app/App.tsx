import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { useAuth } from '../hooks/auth-context'
import { AuthProvider } from '../hooks/useAuth'
import { MerchantLayout } from '../layouts/MerchantLayout'
import { LoginPage } from '../modules/auth/LoginPage'
import { DashboardPage } from '../modules/dashboard/DashboardPage'
import { DevelopersPage } from '../modules/developers/DevelopersPage'
import { DisputesPage } from '../modules/disputes/DisputesPage'
import { OrdersPage } from '../modules/orders/OrdersPage'
import { PaymentsPage } from '../modules/payments/PaymentsPage'
import { RefundsPage } from '../modules/refunds/RefundsPage'
import { ReportsPage } from '../modules/reports/ReportsPage'
import { SettingsPage } from '../modules/settings/SettingsPage'
import { SettlementsPage } from '../modules/settlements/SettlementsPage'
import { WebhooksPage } from '../modules/webhooks/WebhooksPage'

function ProtectedRoutes() {
  const { user, isLoading } = useAuth()

  if (isLoading) {
    return (
      <div className="pf-auth-panel">
        <div className="pf-auth-card">
          <p className="pf-muted">Loading merchant session...</p>
        </div>
      </div>
    )
  }

  if (!user) {
    return <Navigate to="/login" replace />
  }

  return <MerchantLayout />
}

export function App() {
  return (
    <AuthProvider>
      <BrowserRouter>
        <Routes>
          <Route path="/login" element={<LoginPage />} />
          <Route element={<ProtectedRoutes />}>
            <Route index element={<DashboardPage />} />
            <Route path="payments" element={<PaymentsPage />} />
            <Route path="orders" element={<OrdersPage />} />
            <Route path="refunds" element={<RefundsPage />} />
            <Route path="settlements" element={<SettlementsPage />} />
            <Route path="disputes" element={<DisputesPage />} />
            <Route path="developers" element={<DevelopersPage />} />
            <Route path="webhooks" element={<WebhooksPage />} />
            <Route path="reports" element={<ReportsPage />} />
            <Route path="settings" element={<SettingsPage />} />
            <Route path="*" element={<Navigate to="/" replace />} />
          </Route>
        </Routes>
      </BrowserRouter>
    </AuthProvider>
  )
}
