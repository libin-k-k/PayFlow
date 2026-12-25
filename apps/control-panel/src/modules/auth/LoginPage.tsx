import { useState } from 'react'
import type { FormEvent } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router-dom'
import { useAuth } from '../../hooks/useAuth'

interface LocationState {
  from?: string
}

export function LoginPage() {
  const { status, login } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)

  const from = (location.state as LocationState | null)?.from ?? '/'

  if (status === 'authenticated') {
    return <Navigate to={from} replace />
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setIsSubmitting(true)
    setErrorMessage(null)

    try {
      await login(email.trim(), password)
      navigate(from, { replace: true })
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Sign in failed. Try again.')
    } finally {
      setPassword('')
      setIsSubmitting(false)
    }
  }

  return (
    <div className="pf-auth-page">
      <div className="pf-auth-card">
        <div className="pf-brand">
          <img className="pf-brand-mark" src="/logo.png" alt="" />
          <span className="pf-brand-title">PayFlow</span>
          <span className="pf-brand-tag">Control</span>
        </div>
        <h1 className="pf-auth-title">Operator sign in</h1>
        <p className="pf-muted">Platform operators only. Merchant accounts use the merchant panel.</p>

        {errorMessage && (
          <div className="pf-alert pf-alert--error" role="alert">
            {errorMessage}
          </div>
        )}

        <form className="pf-form" onSubmit={handleSubmit} noValidate>
          <label className="pf-field">
            <span className="pf-label">Email</span>
            <input
              className="pf-input"
              type="email"
              name="email"
              autoComplete="username"
              required
              value={email}
              onChange={(event) => setEmail(event.target.value)}
            />
          </label>
          <label className="pf-field">
            <span className="pf-label">Password</span>
            <input
              className="pf-input"
              type="password"
              name="password"
              autoComplete="current-password"
              required
              value={password}
              onChange={(event) => setPassword(event.target.value)}
            />
          </label>
          <button type="submit" className="pf-btn pf-btn--primary pf-btn--block" disabled={isSubmitting}>
            {isSubmitting ? 'Signing in...' : 'Sign in'}
          </button>
        </form>
      </div>
    </div>
  )
}
