import { useCallback, useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchApiKeys, revokeApiKey } from '../../services/api'
import type { ApiKeyRecord } from '../../types'
import { formatDateTime } from '../../utils/format'

export function DevelopersPage() {
  const [items, setItems] = useState<ApiKeyRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [successMessage, setSuccessMessage] = useState<string | null>(null)
  const [pendingRevoke, setPendingRevoke] = useState<ApiKeyRecord | null>(null)
  const [isRevoking, setIsRevoking] = useState(false)

  const loadKeys = useCallback(async () => {
    setIsLoading(true)
    setErrorMessage(null)
    try {
      const res = await fetchApiKeys()
      setItems(res.items)
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Failed to load API keys.')
    } finally {
      setIsLoading(false)
    }
  }, [])

  useEffect(() => {
    void loadKeys()
  }, [loadKeys])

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
    <div>
      <PageHeader
        title="Developers & API Keys"
        description="Manage merchant API keys. Secret values are never stored or exposed in the browser."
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

      {pendingRevoke && (
        <div className="pf-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="revoke-title">
          <div className="pf-modal">
            <h2 id="revoke-title" className="pf-section-title">
              Revoke API Key?
            </h2>
            <p className="pf-muted mt-2">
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
