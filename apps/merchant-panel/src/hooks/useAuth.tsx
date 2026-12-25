import { createContext, useCallback, useContext, useEffect, useState } from 'react'
import type { ReactNode } from 'react'
import {
  clearStoredToken,
  fetchCurrentSession,
  getStoredToken,
  loginMerchant,
  logoutMerchant,
  setStoredToken,
} from '../services/api'
import type { AuthUser, MerchantProfile } from '../types'

interface AuthContextValue {
  user: AuthUser | null
  merchant: MerchantProfile | null
  isLoading: boolean
  login: (email: string, password: string) => Promise<void>
  logout: () => Promise<void>
}

const AuthContext = createContext<AuthContextValue | null>(null)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<AuthUser | null>(null)
  const [merchant, setMerchant] = useState<MerchantProfile | null>(null)
  const [isLoading, setIsLoading] = useState(true)

  useEffect(() => {
    const token = getStoredToken()
    if (!token) {
      setIsLoading(false)
      return
    }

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
          clearStoredToken()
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
    setStoredToken(payload.token)
    setUser(payload.user)
    setMerchant(payload.merchant)
  }, [])

  const logout = useCallback(async () => {
    try {
      await logoutMerchant()
    } catch {
      // Clear local session even if server token already expired.
    } finally {
      clearStoredToken()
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

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext)
  if (!ctx) {
    throw new Error('useAuth must be used inside AuthProvider')
  }
  return ctx
}
