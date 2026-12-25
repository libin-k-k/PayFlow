import { useEffect, useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { createApiKey, fetchApiKeys, revokeApiKey } from '../../services/api'
import type { ApiKeyRecord, CreatedApiKeyRecord } from '../../types'
import { formatDateTime } from '../../utils/format'

export function DevelopersPage() {
  const [items, setItems] = useState<ApiKeyRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [successMessage, setSuccessMessage] = useState<string | null>(null)
  const [pendingRevoke, setPendingRevoke] = useState<ApiKeyRecord | null>(null)
  const [isRevoking, setIsRevoking] = useState(false)

  const [isCreateOpen, setIsCreateOpen] = useState(false)
  const [keyName, setKeyName] = useState('')
  const [keyMode, setKeyMode] = useState<'test' | 'live'>('test')
  const [validationError, setValidationError] = useState<string | null>(null)
  const [isCreating, setIsCreating] = useState(false)
  const [createdKey, setCreatedKey] = useState<CreatedApiKeyRecord | null>(null)
  const [copiedSecret, setCopiedSecret] = useState(false)

  useEffect(() => {
    let cancelled = false
    fetchApiKeys()
      .then((res) => {
        if (!cancelled) {
          setItems(res.items)
          setErrorMessage(null)
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load API keys.')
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

  async function handleCreateSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const trimmedName = keyName.trim()
    if (trimmedName.length < 2) {
      setValidationError('Key name must be at least 2 characters.')
      return
    }

    setValidationError(null)
    setErrorMessage(null)
    setSuccessMessage(null)
    setIsCreating(true)

    try {
      const created = await createApiKey(trimmedName, keyMode)
      setCreatedKey(created)
      setCopiedSecret(false)
      setItems((prev) => [
        {
          id: created.id,
          name: created.name,
          mode: created.mode,
          key_prefix: created.key_prefix,
          status: created.status,
          last_used_at: null,
          revoked_at: null,
          created_at: created.created_at,
        },
        ...prev,
      ])
      setKeyName('')
      setKeyMode('test')
      setIsCreateOpen(false)
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Unable to create API key.')
    } finally {
      setIsCreating(false)
    }
  }

  async function handleCopySecret() {
    if (!createdKey) {
      return
    }
    try {
      await navigator.clipboard.writeText(createdKey.secret_key)
      setCopiedSecret(true)
    } catch {
      setErrorMessage('Could not copy to clipboard. Copy the secret manually before closing.')
    }
  }

  async function confirmRevoke() {
    if (!pendingRevoke) {
      return
    }
    setIsRevoking(true)
    setErrorMessage(null)
    setSuccessMessage(null)

    try {
      const updated = await revokeApiKey(pendingRevoke.id)
      setItems((prev) =>
        prev.map((item) => (item.id === updated.id ? { ...item, ...updated } : item)),
      )
      setSuccessMessage(`API key "${updated.name}" (${updated.key_prefix}) has been revoked.`)
      setPendingRevoke(null)
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Unable to revoke API key.')
    } finally {
      setIsRevoking(false)
    }
  }

  return (
    <div className="pf-page">
      <div className="pf-section-header">
        <PageHeader
          title="Developers & API Keys"
          description="Manage merchant API keys. Secret values are shown once on creation and never stored in plaintext."
        />
        <button
          type="button"
          className="pf-btn pf-btn--primary"
          onClick={() => {
            setValidationError(null)
            setIsCreateOpen(true)
          }}
        >
          Create API Key
        </button>
      </div>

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

      {createdKey && (
        <div className="pf-alert pf-alert--success" role="status">
          <div className="pf-section-header">
            <strong>New API key created: {createdKey.name}</strong>
            <div className="pf-secret-actions">
              <button
                type="button"
                className="pf-btn pf-btn--secondary pf-btn--sm"
                onClick={handleCopySecret}
              >
                {copiedSecret ? 'Copied' : 'Copy Secret'}
              </button>
              <button
                type="button"
                className="pf-btn pf-btn--secondary pf-btn--sm"
                onClick={() => setCreatedKey(null)}
              >
                Dismiss
              </button>
            </div>
          </div>
          <p className="pf-mono pf-secret-value">{createdKey.secret_key}</p>
          <p className="pf-muted pf-stack-sm">
            Store this secret safely now. You will not be able to view it again after dismissing this message.
          </p>
        </div>
      )}

      <div className="pf-card">
        {isLoading ? (
          <div className="pf-skeleton" />
        ) : items.length === 0 ? (
          <p className="pf-muted">No API keys configured.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Name</th>
                  <th>Mode</th>
                  <th>Key Prefix</th>
                  <th>Status</th>
                  <th>Last Used</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                {items.map((key) => (
                  <tr key={key.id}>
                    <td>{key.name}</td>
                    <td className="pf-mono">{key.mode.toUpperCase()}</td>
                    <td className="pf-mono">{key.key_prefix}***</td>
                    <td>
                      <StatusBadge status={key.status} />
                    </td>
                    <td>{formatDateTime(key.last_used_at)}</td>
                    <td>
                      <button
                        type="button"
                        className="pf-btn pf-btn--danger pf-btn--sm"
                        disabled={key.status !== 'ACTIVE' || isRevoking}
                        onClick={() => setPendingRevoke(key)}
                      >
                        Revoke
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {isCreateOpen && (
        <div className="pf-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="create-key-title">
          <div className="pf-modal">
            <h2 id="create-key-title" className="pf-section-title">
              Create API Key
            </h2>
            <p className="pf-muted pf-stack-sm">
              Generate a new merchant API key for server-to-server integration.
            </p>
            <form className="pf-form" onSubmit={handleCreateSubmit} noValidate>
              {validationError && (
                <div className="pf-alert pf-alert--error" role="alert">
                  {validationError}
                </div>
              )}

              <div className="pf-field">
                <label htmlFor="api-key-name" className="pf-label">
                  Key Name
                </label>
                <input
                  id="api-key-name"
                  type="text"
                  className="pf-input"
                  value={keyName}
                  onChange={(e) => setKeyName(e.target.value)}
                  placeholder="Checkout Backend"
                  maxLength={120}
                  disabled={isCreating}
                  required
                />
              </div>

              <div className="pf-field">
                <label htmlFor="api-key-mode" className="pf-label">
                  Mode
                </label>
                <select
                  id="api-key-mode"
                  className="pf-input"
                  value={keyMode}
                  onChange={(e) => setKeyMode(e.target.value as 'test' | 'live')}
                  disabled={isCreating}
                >
                  <option value="test">Test (Sandbox)</option>
                  <option value="live">Live (Simulated Production)</option>
                </select>
              </div>

              <div className="pf-modal-actions">
                <button
                  type="button"
                  className="pf-btn pf-btn--secondary"
                  disabled={isCreating}
                  onClick={() => setIsCreateOpen(false)}
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  className="pf-btn pf-btn--primary"
                  disabled={isCreating}
                >
                  {isCreating ? 'Creating...' : 'Create Key'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {pendingRevoke && (
        <div className="pf-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="revoke-title">
          <div className="pf-modal">
            <h2 id="revoke-title" className="pf-section-title">
              Revoke API Key?
            </h2>
            <p className="pf-muted pf-stack-sm">
              Revoking <strong>{pendingRevoke.name}</strong> (<span className="pf-mono">{pendingRevoke.key_prefix}***</span>)
              immediately blocks any requests using this key. This action cannot be undone.
            </p>
            <div className="pf-modal-actions">
              <button
                type="button"
                className="pf-btn pf-btn--secondary"
                disabled={isRevoking}
                onClick={() => setPendingRevoke(null)}
              >
                Cancel
              </button>
              <button
                type="button"
                className="pf-btn pf-btn--danger"
                disabled={isRevoking}
                onClick={confirmRevoke}
              >
                {isRevoking ? 'Revoking...' : 'Confirm Revoke'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
