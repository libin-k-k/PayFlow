import { NavLink, Outlet } from 'react-router-dom'
import { StatusBadge } from '../components/StatusBadge'
import { useAuth } from '../hooks/useAuth'
import { useCoreHealth } from '../hooks/useCoreHealth'
import type { NavItem } from '../types'

const NAV_ITEMS: NavItem[] = [
  { label: 'Dashboard', path: '/' },
  { label: 'Merchants', path: '/merchants', permission: 'platform.merchants.view' },
  { label: 'KYC', path: '/kyc', permission: 'platform.kyc.view' },
  { label: 'Transactions', path: '/transactions', permission: 'platform.payments.view' },
  { label: 'Providers', path: '/providers', permission: 'platform.providers.view' },
  { label: 'Routing', path: '/routing', permission: 'platform.providers.view' },
  { label: 'Risk', path: '/risk', permission: 'platform.risk.evaluate' },
  { label: 'Settlements', path: '/settlements', permission: 'platform.settlements.view' },
  { label: 'Reconciliation', path: '/reconciliation', permission: 'platform.reconciliation.view' },
  { label: 'Disputes', path: '/disputes', permission: 'platform.disputes.view' },
  { label: 'Webhooks', path: '/webhooks', permission: 'platform.webhooks.view' },
  { label: 'System Health', path: '/system-health', permission: 'platform.providers.view' },
  { label: 'Audit Logs', path: '/audit-logs', permission: 'platform.audit.view' },
]

export function AdminLayout() {
  const coreStatus = useCoreHealth()
  const { user, hasPermission, logout } = useAuth()
  const healthLabel =
    coreStatus === 'online' ? 'ONLINE' : coreStatus === 'offline' ? 'OFFLINE' : 'CHECKING'
  const visibleItems = NAV_ITEMS.filter((item) => !item.permission || hasPermission(item.permission))

  return (
    <div className="pf-shell">
      <aside className="pf-sidebar">
        <div className="pf-brand-bar">
          <div className="pf-brand">
            <img className="pf-brand-mark" src="/logo.png" alt="" />
            <span className="pf-brand-title">PayFlow</span>
          </div>
          <span className="pf-brand-tag">Control</span>
        </div>
        <nav className="pf-nav" aria-label="Control panel navigation">
          {visibleItems.map((item) => (
            <NavLink
              key={item.path}
              to={item.path}
              end={item.path === '/'}
              className={({ isActive }) =>
                `pf-nav-link ${isActive ? 'pf-nav-link--active' : ''}`
              }
            >
              {item.label}
            </NavLink>
          ))}
        </nav>
        <div className="pf-sidebar-footer">
          <div className="pf-footer-row">
            <span>Core API</span>
            <StatusBadge status={healthLabel} />
          </div>
          {user && (
            <div className="pf-user-chip">
              <span className="pf-user-name">{user.name}</span>
              <span className="pf-user-role">{user.role}</span>
            </div>
          )}
          <button type="button" className="pf-btn pf-btn--ghost pf-btn--block" onClick={() => void logout()}>
            Sign out
          </button>
        </div>
      </aside>
      <main className="pf-main">
        <Outlet />
      </main>
    </div>
  )
}
