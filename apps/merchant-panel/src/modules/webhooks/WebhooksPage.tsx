import { useEffect, useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import {
  fetchWebhookEndpoint,
  rotateWebhookSecret,
  upsertWebhookEndpoint,
} from '../../services/api'
import type { WebhookEndpointRecord } from '../../types'
import { formatDateTime } from '../../utils/format'

export function WebhooksPage() {
  const [endpoint, setEndpoint] = useState<WebhookEndpointRecord | null>(null)
  const [url, setUrl] = useState('')
  const [isLoading, setIsLoading] = useState(true)
  const [isSaving, setIsSaving] = useState(false)
  const [isRotating, setIsRotating] = useState(false)
  const [pendingRotate, setPendingRotate] = useState(false)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [validationError, setValidationError] = useState<string | null>(null)
  const [successMessage, setSuccessMessage] = useState<string | null>(null)
  const [revealedSecret, setRevealedSecret] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchWebhookEndpoint()
      .then((data) => {
        if (!cancelled) {
          setEndpoint(data)
          setUrl(data?.url ?? '')
          setErrorMessage(null)
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load webhook endpoint.')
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

  async function handleSave(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const trimmed = url.trim()
    if (!trimmed.startsWith('https://') && !trimmed.startsWith('http://')) {
      setValidationError('Enter a full webhook URL, including https://.')
      return
    }

    setValidationError(null)
    setErrorMessage(null)
    setSuccessMessage(null)
    setIsSaving(true)

    try {
      const saved = await upsertWebhookEndpoint(trimmed)
      setEndpoint(saved)
      setUrl(saved.url)
      if (saved.secret) {
        setRevealedSecret(saved.secret)
        setSuccessMessage('Webhook endpoint created. Copy the signing secret now. It will not be shown again.')
      } else {
        setSuccessMessage('Webhook URL updated.')
      }
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Unable to save webhook endpoint.')
    } finally {
      setIsSaving(false)
    }
  }

  async function handleRotate() {
    setIsRotating(true)
    setErrorMessage(null)
    setSuccessMessage(null)
    try {
      const rotated = await rotateWebhookSecret()
      setEndpoint(rotated)
      setRevealedSecret(rotated.secret ?? null)
      setPendingRotate(false)
      setSuccessMessage('Signing secret rotated. Copy the new secret now. It will not be shown again.')
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Unable to rotate webhook secret.')
    } finally {
      setIsRotating(false)
    }
  }

  return (
    <div className="pf-page">
      <PageHeader
        title="Webhooks"
        description="Register the HTTPS URL that receives signed PayFlow events. The signing secret is shown only once."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      {successMessage && (
        <div className="pf-alert pf-alert--success" role="status">
          {successMessage}
        </div>
      )}
      {isLoading ? (
        <div className="pf-card">
          <p className="pf-muted">Loading webhook endpoint...</p>
        </div>
      ) : (
        <div className="pf-split-grid">
          <div className="pf-card">
            <h2 className="pf-section-title">Current endpoint</h2>
            {endpoint ? (
              <dl className="pf-detail-list">
                <div className="pf-detail-row">
                  <dt className="pf-muted">URL</dt>
                  <dd className="pf-mono">{endpoint.url}</dd>
                </div>
                <div className="pf-detail-row">
                  <dt className="pf-muted">Status</dt>
                  <dd>
                    <StatusBadge status={endpoint.status} />
                  </dd>
                </div>
                <div className="pf-detail-row">
                  <dt className="pf-muted">Secret</dt>
                  <dd>{endpoint.secret_configured ? 'Configured' : 'Not configured'}</dd>
                </div>
                <div className="pf-detail-row">
                  <dt className="pf-muted">Updated</dt>
                  <dd>{formatDateTime(endpoint.updated_at)}</dd>
                </div>
              </dl>
            ) : (
              <p className="pf-muted">No webhook URL is registered yet. Events stay pending until one is saved.</p>
            )}
            {revealedSecret && (
              <div className="pf-alert pf-alert--success" role="status">
                <p>Signing secret</p>
                <p className="pf-secret-value pf-mono">{revealedSecret}</p>
              </div>
            )}
            {endpoint && (
              <div className="pf-row-actions">
                {pendingRotate ? (
                  <>
                    <button
                      type="button"
                      className="pf-btn pf-btn--danger"
                      disabled={isRotating}
                      onClick={() => void handleRotate()}
                    >
                      {isRotating ? 'Rotating...' : 'Confirm rotate secret'}
                    </button>
                    <button
                      type="button"
                      className="pf-btn pf-btn--ghost"
                      disabled={isRotating}
                      onClick={() => setPendingRotate(false)}
                    >
                      Cancel
                    </button>
                  </>
                ) : (
                  <button
                    type="button"
                    className="pf-btn pf-btn--ghost"
                    onClick={() => {
                      setPendingRotate(true)
                      setSuccessMessage(null)
                    }}
                  >
                    Rotate secret
                  </button>
                )}
              </div>
            )}
          </div>
          <div className="pf-card">
            <h2 className="pf-section-title">Save webhook URL</h2>
            <form className="pf-form" onSubmit={handleSave} noValidate>
              {validationError && (
                <div className="pf-alert pf-alert--error" role="alert">
                  {validationError}
                </div>
              )}
              <div className="pf-field">
                <label htmlFor="merchant-webhook-url" className="pf-label">
                  Endpoint URL
                </label>
                <input
                  id="merchant-webhook-url"
                  type="url"
                  className="pf-input"
                  value={url}
                  onChange={(event) => setUrl(event.target.value)}
                  maxLength={500}
                  disabled={isSaving}
                  required
                />
              </div>
              <button type="submit" className="pf-btn pf-btn--primary" disabled={isSaving}>
                {isSaving ? 'Saving...' : 'Save endpoint'}
              </button>
            </form>
          </div>
        </div>
      )}
    </div>
  )
}
