import { useCallback, useEffect, useMemo, useState } from 'react'
import type { ReactNode } from 'react'
import {
  ApiError,
  clearStoredToken,
  fetchCurrentUser,
  getStoredToken,
  login as loginRequest,
  logoutRequest,
  onUnauthorized,
  setStoredToken,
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
  const [status, setStatus] = useState<AuthStatus>(() => (getStoredToken() ? 'loading' : 'anonymous'))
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
          clearStoredToken()
          setStatus('anonymous')
        }
      })
      .catch(() => {
        if (!cancelled) {
          clearStoredToken()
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
      // Revoke the token right away so a merchant login does not leave a live session behind.
      setStoredToken(payload.token)
      await logoutRequest().catch(() => undefined)
      clearStoredToken()
      throw new ApiError('This account does not have control panel access.', 403, 'FORBIDDEN')
    }

    setStoredToken(payload.token)
    setUser(payload.user)
    setStatus('authenticated')
  }, [])

  const logout = useCallback(async () => {
    await logoutRequest().catch(() => undefined)
    clearStoredToken()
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
