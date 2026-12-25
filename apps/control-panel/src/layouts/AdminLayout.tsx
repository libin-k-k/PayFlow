import { NavLink, Outlet } from 'react-router-dom'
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

  return (
    <div className="flex min-h-screen bg-slate-950 text-slate-100">
      <aside className="flex w-64 flex-col border-r border-slate-800 bg-slate-900">
        <div className="flex h-16 items-center justify-between border-b border-slate-800 px-6">
          <span className="text-lg font-bold tracking-tight text-emerald-400">PayFlow</span>
          <span className="rounded-full bg-emerald-500/10 px-2.5 py-0.5 text-xs font-medium text-emerald-300">
            Control
          </span>
        </div>
        <nav className="flex-1 space-y-1 overflow-y-auto p-3">
          {NAV_ITEMS.map((item) => (
            <NavLink
              key={item.path}
              to={item.path}
              end={item.path === '/'}
              className={({ isActive }) =>
                `block rounded-lg px-3 py-2 text-sm font-medium transition-colors ${
                  isActive
                    ? 'bg-emerald-500/15 text-emerald-300'
                    : 'text-slate-400 hover:bg-slate-800 hover:text-slate-100'
                }`
              }
            >
              {item.label}
            </NavLink>
          ))}
        </nav>
        <div className="border-t border-slate-800 p-4 text-xs text-slate-400">
          Core API:{' '}
          <span
            className={
              coreStatus === 'online'
                ? 'font-medium text-emerald-400'
                : coreStatus === 'offline'
                  ? 'font-medium text-amber-400'
                  : 'font-medium text-slate-400'
            }
          >
            {coreStatus}
          </span>
        </div>
      </aside>
      <main className="flex-1 p-8">
        <Outlet />
      </main>
    </div>
  )
}
