import type { ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { useAuth } from '../hooks/useAuth'
import { PageHeader } from './PageHeader'

interface ProtectedRouteProps {
  permission?: string
  children: ReactNode
}

/**
 * Hides screens from people who are not signed in. This is a usability guard only.
 * The Laravel API enforces the real permission checks on every request.
 */
export function ProtectedRoute({ permission, children }: ProtectedRouteProps) {
  const { status, hasPermission } = useAuth()
  const location = useLocation()

  if (status === 'loading') {
    return <div className="pf-session-loading">Checking session...</div>
  }

  if (status === 'anonymous') {
    return <Navigate to="/login" replace state={{ from: location.pathname }} />
  }

  if (permission && !hasPermission(permission)) {
    return (
      <div className="pf-page">
        <PageHeader title="Access denied" description="Your role does not include this screen." />
        <div className="pf-alert pf-alert--error" role="alert">
          Ask a platform administrator if you need access to this area.
        </div>
      </div>
    )
  }

  return <>{children}</>
}
