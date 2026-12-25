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
      <section className="pf-auth-hero">
        <div className="pf-brand">
          <span className="pf-brand-mark" aria-hidden="true">
            PF
          </span>
          <span className="pf-brand-title">PayFlow</span>
        </div>
        <div className="pf-auth-hero-copy">
          <h1 className="pf-auth-hero-title">Merchant treasury, payments, and settlements in one workspace.</h1>
          <p className="pf-auth-hero-text">
            Sign in to inspect captured volume, ledger balances, API keys, and settlement batches
            from the Laravel financial core.
          </p>
        </div>
        <p className="pf-auth-hero-foot">Simulated payment infrastructure. No real money movement.</p>
      </section>

      <div className="pf-auth-panel">
        <div className="pf-auth-card">
          <h2 className="pf-auth-heading">Sign in to your merchant workspace</h2>
          <p className="pf-muted">
            Use a seeded demo merchant account to review live payments, orders, settlements, and API
            keys.
          </p>

          {errorMessage && (
            <div className="pf-alert pf-alert--error" role="alert">
              {errorMessage}
            </div>
          )}

          <form className="pf-form" onSubmit={handleSubmit} noValidate>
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
              className="pf-btn pf-btn--primary pf-btn--block"
              disabled={isSubmitting}
            >
              {isSubmitting ? 'Signing in...' : 'Sign in'}
            </button>
          </form>

          <div className="pf-auth-demo">
            <p className="pf-muted">Quick-fill seeded demo accounts:</p>
            <div className="pf-auth-demo-actions">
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
    </div>
  )
}
