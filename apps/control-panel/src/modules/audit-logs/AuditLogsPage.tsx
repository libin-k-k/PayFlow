import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { fetchAuditLogs } from '../../services/api'
import type { AuditLogRecord, PaginationMeta } from '../../types'
import { formatDateTime } from '../../utils/format'

export function AuditLogsPage() {
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<AuditLogRecord[]>([])
  const [pagination, setPagination] = useState<PaginationMeta | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    let cancelled = false
    fetchAuditLogs({ page, per_page: 25, signal: controller.signal })
      .then((result) => {
        if (!cancelled) {
          setItems(result.items)
          setPagination(result.pagination)
          setErrorMessage(null)
        }
      })
      .catch((err) => {
        if (!cancelled && !controller.signal.aborted) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load audit logs.')
        }
      })
      .finally(() => {
        if (!cancelled) {
          setIsLoading(false)
        }
      })
    return () => {
      cancelled = true
      controller.abort()
    }
  }, [page])

  return (
    <div className="pf-page">
      <PageHeader
        title="Audit Logs"
        description="Operator actions recorded by the financial core. Secrets are not stored in this list."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-card">
        {isLoading ? (
          <p className="pf-muted">Loading audit logs...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">No audit records yet.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>When</th>
                  <th>Action</th>
                  <th>Resource</th>
                  <th>Merchant</th>
                  <th>Actor</th>
                  <th>Request</th>
                </tr>
              </thead>
              <tbody>
                {items.map((log) => (
                  <tr key={log.id}>
                    <td>{formatDateTime(log.created_at)}</td>
                    <td className="pf-mono">{log.action}</td>
                    <td className="pf-mono">
                      {log.resource_type ?? '-'} {log.resource_id ?? ''}
                    </td>
                    <td className="pf-mono">{log.merchant_id ?? '-'}</td>
                    <td className="pf-mono">{log.actor_user_id ?? '-'}</td>
                    <td className="pf-mono">{log.request_id ?? '-'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {pagination && pagination.last_page > 1 && (
          <div className="pf-pagination">
            <button
              type="button"
              className="pf-btn pf-btn--ghost pf-btn--sm"
              disabled={page <= 1 || isLoading}
              onClick={() => {
                setIsLoading(true)
                setErrorMessage(null)
                setPage((current) => Math.max(1, current - 1))
              }}
            >
              Previous
            </button>
            <p className="pf-muted">
              Page {pagination.current_page} of {pagination.last_page} ({pagination.total} records)
            </p>
            <button
              type="button"
              className="pf-btn pf-btn--ghost pf-btn--sm"
              disabled={page >= pagination.last_page || isLoading}
              onClick={() => {
                setIsLoading(true)
                setErrorMessage(null)
                setPage((current) => current + 1)
              }}
            >
              Next
            </button>
          </div>
        )}
      </div>
    </div>
  )
}
