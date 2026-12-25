import { NavLink, Outlet } from 'react-router-dom'
import { useApiHealth } from '../hooks/useApiHealth'
import type { NavItem } from '../types'

const NAV_ITEMS: NavItem[] = [
  { label: 'Dashboard', path: '/' },
  { label: 'Payments', path: '/payments' },
  { label: 'Orders', path: '/orders' },
  { label: 'Refunds', path: '/refunds' },
  { label: 'Settlements', path: '/settlements' },
  { label: 'Disputes', path: '/disputes' },
  { label: 'Developers', path: '/developers' },
  { label: 'Reports', path: '/reports' },
  { label: 'Settings', path: '/settings' },
]

export function MerchantLayout() {
  const apiStatus = useApiHealth()

  return (
    <div className="flex min-h-screen bg-slate-50">
      <aside className="flex w-64 flex-col border-r border-slate-200 bg-white">
        <div className="flex h-16 items-center justify-between border-b border-slate-200 px-6">
          <span className="text-lg font-bold tracking-tight text-indigo-600">PayFlow</span>
          <span className="rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-medium text-indigo-700">
            Merchant
          </span>
        </div>
        <nav className="flex-1 space-y-1 p-3">
          {NAV_ITEMS.map((item) => (
            <NavLink
              key={item.path}
              to={item.path}
              end={item.path === '/'}
              className={({ isActive }) =>
                `block rounded-lg px-3 py-2 text-sm font-medium transition-colors ${
                  isActive
                    ? 'bg-indigo-50 text-indigo-700'
                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                }`
              }
            >
              {item.label}
            </NavLink>
          ))}
        </nav>
        <div className="border-t border-slate-200 p-4 text-xs text-slate-500">
          API Core:{' '}
          <span
            className={
              apiStatus === 'online'
                ? 'font-medium text-emerald-600'
                : apiStatus === 'offline'
                  ? 'font-medium text-amber-600'
                  : 'font-medium text-slate-500'
            }
          >
            {apiStatus}
          </span>
        </div>
      </aside>
      <main className="flex-1 p-8">
        <Outlet />
      </main>
    </div>
  )
}
