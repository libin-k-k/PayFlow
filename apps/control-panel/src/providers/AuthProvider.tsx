import { useCallback, useEffect, useMemo, useState } from 'react'
import type { ReactNode } from 'react'
import {
  ApiError,
  fetchCurrentUser,
  login as loginRequest,
  logoutRequest,
  onUnauthorized,
} from '../services/api'
import { AuthContext } from '../hooks/useAuth'
import type { AuthContextValue, AuthStatus } from '../hooks/useAuth'
import type { AdminUser } from '../types'

/**
 * Control panel access requires at least one platform.* permission.
 * Merchant accounts have none, so they cannot use this panel even with a valid token.
 */
function hasPlatformAccess(user: AdminUser): boolean {
  return user.permissions.some((permission) => permission.startsWith('platform.'))
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [status, setStatus] = useState<AuthStatus>('loading')
  const [user, setUser] = useState<AdminUser | null>(null)

  useEffect(() => {
    if (status !== 'loading') {
      return
    }

    let cancelled = false
    fetchCurrentUser()
      .then((currentUser) => {
        if (cancelled) return
        if (hasPlatformAccess(currentUser)) {
          setUser(currentUser)
          setStatus('authenticated')
        } else {
          setStatus('anonymous')
        }
      })
      .catch(() => {
        if (!cancelled) {
          setStatus('anonymous')
        }
      })

    return () => {
      cancelled = true
    }
  }, [status])

  useEffect(() => onUnauthorized(() => {
    setUser(null)
    setStatus('anonymous')
  }), [])

  const login = useCallback(async (email: string, password: string) => {
    const payload = await loginRequest(email, password)

    if (!hasPlatformAccess(payload.user)) {
      // Revoke the session right away so a merchant login does not leave a live cookie behind.
      await logoutRequest().catch(() => undefined)
      throw new ApiError('This account does not have control panel access.', 403, 'FORBIDDEN')
    }

    setUser(payload.user)
    setStatus('authenticated')
  }, [])

  const logout = useCallback(async () => {
    await logoutRequest().catch(() => undefined)
    setUser(null)
    setStatus('anonymous')
  }, [])

  const value = useMemo<AuthContextValue>(
    () => ({
      status,
      user,
      hasPermission: (permission: string) => user?.permissions.includes(permission) ?? false,
      login,
      logout,
    }),
    [status, user, login, logout],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}
