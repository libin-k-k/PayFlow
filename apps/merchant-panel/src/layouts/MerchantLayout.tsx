import { NavLink, Outlet, useNavigate } from 'react-router-dom'
import { StatusBadge } from '../components/StatusBadge'
import { useApiHealth } from '../hooks/useApiHealth'
import { useAuth } from '../hooks/auth-context'
import type { NavItem } from '../types'

const NAV_ITEMS: NavItem[] = [
  { label: 'Dashboard', path: '/' },
  { label: 'Payments', path: '/payments' },
  { label: 'Orders', path: '/orders' },
  { label: 'Refunds', path: '/refunds' },
  { label: 'Settlements', path: '/settlements' },
  { label: 'Disputes', path: '/disputes' },
  { label: 'Developers', path: '/developers' },
  { label: 'Webhooks', path: '/webhooks' },
  { label: 'Reports', path: '/reports' },
  { label: 'Settings', path: '/settings' },
]

export function MerchantLayout() {
  const apiStatus = useApiHealth()
  const { user, merchant, logout } = useAuth()
  const navigate = useNavigate()

  async function handleLogout() {
    await logout()
    navigate('/login', { replace: true })
  }

  const healthLabel =
    apiStatus === 'online' ? 'ONLINE' : apiStatus === 'offline' ? 'OFFLINE' : 'CHECKING'

  return (
    <div className="pf-shell">
      <aside className="pf-sidebar">
        <div className="pf-brand-bar">
          <div className="pf-brand">
            <img className="pf-brand-mark" src="/logo.png" alt="" />
            <span className="pf-brand-title">PayFlow</span>
          </div>
          <span className="pf-brand-tag">Merchant</span>
        </div>

        {merchant && (
          <div className="pf-merchant-meta">
            <p className="pf-merchant-name">{merchant.business_name}</p>
            <p className="pf-merchant-sub">
              {merchant.code} ({merchant.currency})
            </p>
          </div>
        )}

        <nav className="pf-nav" aria-label="Merchant navigation">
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
            <span>API Core</span>
            <StatusBadge status={healthLabel} />
          </div>
          {user && (
            <div className="pf-footer-row">
              <span className="pf-footer-email">{user.email}</span>
              <button
                type="button"
                className="pf-btn pf-btn--secondary pf-btn--sm"
                onClick={handleLogout}
              >
                Sign out
              </button>
            </div>
          )}
        </div>
      </aside>

      <main className="pf-main">
        <Outlet />
      </main>
    </div>
  )
}
