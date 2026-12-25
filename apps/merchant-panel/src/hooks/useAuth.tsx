import { useCallback, useEffect, useState } from 'react'
import type { ReactNode } from 'react'
import {
  fetchCurrentSession,
  loginMerchant,
  logoutMerchant,
} from '../services/api'
import type { AuthUser, MerchantProfile } from '../types'
import { AuthContext } from './auth-context'

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<AuthUser | null>(null)
  const [merchant, setMerchant] = useState<MerchantProfile | null>(null)
  const [isLoading, setIsLoading] = useState(true)

  useEffect(() => {
    let cancelled = false
    fetchCurrentSession()
      .then((session) => {
        if (!cancelled) {
          setUser(session.user)
          setMerchant(session.merchant)
        }
      })
      .catch(() => {
        if (!cancelled) {
          setUser(null)
          setMerchant(null)
        }
      })
      .finally(() => {
        if (!cancelled) {
          setIsLoading(false)
        }
      })

    return () => {
      cancelled = true
    }
  }, [])

  const login = useCallback(async (email: string, password: string) => {
    const payload = await loginMerchant(email, password)
    setUser(payload.user)
    setMerchant(payload.merchant)
  }, [])

  const logout = useCallback(async () => {
    try {
      await logoutMerchant()
    } catch {
      // Clear local session even if server token already expired.
    } finally {
      setUser(null)
      setMerchant(null)
    }
  }, [])

  return (
    <AuthContext.Provider value={{ user, merchant, isLoading, login, logout }}>
      {children}
    </AuthContext.Provider>
  )
}
