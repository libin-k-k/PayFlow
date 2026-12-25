import { NavLink, Outlet } from 'react-router-dom'
import { StatusBadge } from '../components/StatusBadge'
import { useCoreHealth } from '../hooks/useCoreHealth'
import type { NavItem } from '../types'

const NAV_ITEMS: NavItem[] = [
  { label: 'Dashboard', path: '/' },
  { label: 'Merchants', path: '/merchants' },
  { label: 'KYC', path: '/kyc' },
  { label: 'Transactions', path: '/transactions' },
  { label: 'Providers', path: '/providers' },
  { label: 'Routing', path: '/routing' },
  { label: 'Risk', path: '/risk' },
  { label: 'Settlements', path: '/settlements' },
  { label: 'Reconciliation', path: '/reconciliation' },
  { label: 'Disputes', path: '/disputes' },
  { label: 'Webhooks', path: '/webhooks' },
  { label: 'System Health', path: '/system-health' },
  { label: 'Audit Logs', path: '/audit-logs' },
]

export function AdminLayout() {
  const coreStatus = useCoreHealth()
  const healthLabel =
    coreStatus === 'online' ? 'ONLINE' : coreStatus === 'offline' ? 'OFFLINE' : 'CHECKING'

  return (
    <div className="pf-shell">
      <aside className="pf-sidebar">
        <div className="pf-brand-bar">
          <div className="pf-brand">
            <span className="pf-brand-mark" aria-hidden="true">
              PF
            </span>
            <span className="pf-brand-title">PayFlow</span>
          </div>
          <span className="pf-brand-tag">Control</span>
        </div>
        <nav className="pf-nav" aria-label="Control panel navigation">
          {NAV_ITEMS.map((item) => (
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
        </div>
      </aside>
      <main className="pf-main">
        <Outlet />
      </main>
    </div>
  )
}
