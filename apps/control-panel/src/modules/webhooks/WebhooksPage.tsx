import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { fetchWebhookDlq } from '../../services/api'
import type { DeadLetterItem } from '../../types'

export function WebhooksPage() {
  const [items, setItems] = useState<DeadLetterItem[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchWebhookDlq()
      .then((result) => {
        if (!cancelled) {
          setItems(result.items ?? [])
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load webhook DLQ.')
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

  return (
    <div className="pf-page">
      <PageHeader
        title="Webhooks"
        description="Inspect dead-lettered merchant webhook events. Signing secrets are never shown."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-card">
        {isLoading ? (
          <p className="pf-muted">Loading dead-letter queue...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">Dead-letter queue is empty.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Event ID</th>
                  <th>Type</th>
                  <th>Target</th>
                  <th>Attempts</th>
                  <th>Last Error</th>
                </tr>
              </thead>
              <tbody>
                {items.map((item) => (
                  <tr key={item.event.event_id}>
                    <td className="pf-mono">{item.event.event_id}</td>
                    <td>{item.event.event_type}</td>
                    <td className="pf-mono">{item.event.target_url}</td>
                    <td>{item.attempts}</td>
                    <td>{item.last_error}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  )
}
