import { useCallback, useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { useAuth } from '../../hooks/useAuth'
import { fetchWebhookDlq, replayWebhookEvent } from '../../services/api'
import type { DeadLetterItem } from '../../types'

export function WebhooksPage() {
  const { hasPermission } = useAuth()
  const canReplay = hasPermission('platform.webhooks.manage')
  const [items, setItems] = useState<DeadLetterItem[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [pendingReplayId, setPendingReplayId] = useState<string | null>(null)
  const [replayingId, setReplayingId] = useState<string | null>(null)

  const refresh = useCallback(async () => {
    const result = await fetchWebhookDlq()
    setItems(result.items ?? [])
  }, [])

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

  async function handleReplay(eventId: string) {
    setReplayingId(eventId)
    setErrorMessage(null)
    setNotice(null)

    try {
      const result = await replayWebhookEvent(eventId)
      setNotice(`Replay of ${eventId} finished with outcome ${result.outcome}.`)
      await refresh()
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Replay failed.')
    } finally {
      setReplayingId(null)
      setPendingReplayId(null)
    }
  }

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
      {notice && (
        <div className="pf-alert pf-alert--success" role="status">
          {notice}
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
                  <th>Replays</th>
                  <th>Last Error</th>
                  {canReplay && <th>Action</th>}
                </tr>
              </thead>
              <tbody>
                {items.map((item) => {
                  const eventId = item.event.event_id
                  const isConfirming = pendingReplayId === eventId
                  const isReplaying = replayingId === eventId

                  return (
                    <tr key={eventId}>
                      <td className="pf-mono">{eventId}</td>
                      <td>{item.event.event_type}</td>
                      <td className="pf-mono">{item.event.target_url}</td>
                      <td>{item.attempts}</td>
                      <td>{item.replay_count}</td>
                      <td>{item.last_error}</td>
                      {canReplay && (
                        <td>
                          {isConfirming ? (
                            <div className="pf-row-actions">
                              <button
                                type="button"
                                className="pf-btn pf-btn--danger pf-btn--sm"
                                disabled={isReplaying}
                                onClick={() => void handleReplay(eventId)}
                              >
                                {isReplaying ? 'Replaying...' : 'Confirm replay'}
                              </button>
                              <button
                                type="button"
                                className="pf-btn pf-btn--ghost pf-btn--sm"
                                disabled={isReplaying}
                                onClick={() => setPendingReplayId(null)}
                              >
                                Cancel
                              </button>
                            </div>
                          ) : (
                            <button
                              type="button"
                              className="pf-btn pf-btn--ghost pf-btn--sm"
                              onClick={() => {
                                setNotice(null)
                                setPendingReplayId(eventId)
                              }}
                            >
                              Replay
                            </button>
                          )}
                        </td>
                      )}
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  )
}
