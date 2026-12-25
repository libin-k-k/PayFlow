import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { MerchantLayout } from '../layouts/MerchantLayout'
import { DashboardPage } from '../modules/dashboard/DashboardPage'
import { DevelopersPage } from '../modules/developers/DevelopersPage'
import { DisputesPage } from '../modules/disputes/DisputesPage'
import { OrdersPage } from '../modules/orders/OrdersPage'
import { PaymentsPage } from '../modules/payments/PaymentsPage'
import { RefundsPage } from '../modules/refunds/RefundsPage'
import { ReportsPage } from '../modules/reports/ReportsPage'
import { SettingsPage } from '../modules/settings/SettingsPage'
import { SettlementsPage } from '../modules/settlements/SettlementsPage'

export function App() {
  return (
    <BrowserRouter>
      <Routes>
        <Route element={<MerchantLayout />}>
          <Route index element={<DashboardPage />} />
          <Route path="payments" element={<PaymentsPage />} />
          <Route path="orders" element={<OrdersPage />} />
          <Route path="refunds" element={<RefundsPage />} />
          <Route path="settlements" element={<SettlementsPage />} />
          <Route path="disputes" element={<DisputesPage />} />
          <Route path="developers" element={<DevelopersPage />} />
          <Route path="reports" element={<ReportsPage />} />
          <Route path="settings" element={<SettingsPage />} />
          <Route path="*" element={<Navigate to="/" replace />} />
        </Route>
      </Routes>
    </BrowserRouter>
  )
}
