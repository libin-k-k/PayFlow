import { useState } from 'react'
import type { FormEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../../hooks/useAuth'

export function LoginPage() {
  const { login } = useAuth()
  const navigate = useNavigate()

  const [email, setEmail] = useState('merchant@acme.test')
  const [password, setPassword] = useState('PayFlow@2026')
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setErrorMessage(null)

    if (!email.trim() || !password.trim()) {
      setErrorMessage('Email and password are required.')
      return
    }

    setIsSubmitting(true)
    try {
      await login(email.trim(), password)
      navigate('/', { replace: true })
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Unable to sign in.')
    } finally {
      setIsSubmitting(false)
    }
  }

  function fillDemoAccount(demoEmail: string) {
    setEmail(demoEmail)
    setPassword('PayFlow@2026')
    setErrorMessage(null)
  }

  return (
    <div className="pf-auth-page">
      <div className="pf-auth-card">
        <div className="pf-section-header">
          <span className="pf-brand-title">PayFlow</span>
          <span className="pf-brand-tag">Merchant Panel</span>
        </div>

        <h1 className="pf-section-title">Sign in to your merchant workspace</h1>
        <p className="pf-muted">
          Use one of the seeded Laravel demo merchant accounts to inspect live payments, orders,
          settlements, and API keys.
        </p>

        {errorMessage && (
          <div className="pf-alert pf-alert--error" role="alert">
            {errorMessage}
          </div>
        )}

        <form onSubmit={handleSubmit} noValidate>
          <div className="pf-field">
            <label className="pf-label" htmlFor="merchant-email">
              Work Email
            </label>
            <input
              id="merchant-email"
              type="email"
              className="pf-input"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              autoComplete="email"
              disabled={isSubmitting}
              required
            />
          </div>

          <div className="pf-field">
            <label className="pf-label" htmlFor="merchant-password">
              Password
            </label>
            <input
              id="merchant-password"
              type="password"
              className="pf-input"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="current-password"
              disabled={isSubmitting}
              required
            />
          </div>

          <button
            type="submit"
            className="pf-btn pf-btn--primary w-full"
            disabled={isSubmitting}
          >
            {isSubmitting ? 'Signing in...' : 'Sign in'}
          </button>
        </form>

        <div className="mt-5 border-t pt-4">
          <p className="pf-muted mb-2">Quick-fill seeded demo accounts:</p>
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className="pf-btn pf-btn--secondary pf-btn--sm"
              onClick={() => fillDemoAccount('merchant@acme.test')}
              disabled={isSubmitting}
            >
              Acme Commerce
            </button>
            <button
              type="button"
              className="pf-btn pf-btn--secondary pf-btn--sm"
              onClick={() => fillDemoAccount('merchant@nova.test')}
              disabled={isSubmitting}
            >
              Nova Digital
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}
