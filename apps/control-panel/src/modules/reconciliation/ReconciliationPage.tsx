import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchReconciliationRuns } from '../../services/api'
import type { PaginationMeta, ReconciliationRunRecord } from '../../types'
import { formatDateTime } from '../../utils/format'

export function ReconciliationPage() {
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<ReconciliationRunRecord[]>([])
  const [pagination, setPagination] = useState<PaginationMeta | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    let cancelled = false

    fetchReconciliationRuns({ page, per_page: 25, signal: controller.signal })
      .then((result) => {
        if (!cancelled) {
          setItems(result.items)
          setPagination(result.pagination)
          setErrorMessage(null)
        }
      })
      .catch((err) => {
        if (!cancelled && !controller.signal.aborted) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load reconciliation runs.')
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
        title="Reconciliation"
        description="Provider statement matches recorded by the financial core."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-card">
        {isLoading ? (
          <p className="pf-muted">Loading reconciliation runs...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">No reconciliation runs have been recorded yet.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Run</th>
                  <th>Merchant</th>
                  <th>Provider</th>
                  <th>Matched</th>
                  <th>Mismatched</th>
                  <th>Status</th>
                  <th>Executed</th>
                </tr>
              </thead>
              <tbody>
                {items.map((run) => (
                  <tr key={run.id}>
                    <td className="pf-mono">{run.id}</td>
                    <td className="pf-mono">{run.merchant_id}</td>
                    <td className="pf-mono">{run.provider_name}</td>
                    <td>{run.matched_count}</td>
                    <td>{run.mismatched_count}</td>
                    <td>
                      <StatusBadge status={run.status} />
                    </td>
                    <td>{formatDateTime(run.executed_at)}</td>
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
                setPage((current) => Math.max(1, current - 1))
              }}
            >
              Previous
            </button>
            <p className="pf-muted">
              Page {pagination.current_page} of {pagination.last_page}
            </p>
            <button
              type="button"
              className="pf-btn pf-btn--ghost pf-btn--sm"
              disabled={page >= pagination.last_page || isLoading}
              onClick={() => {
                setIsLoading(true)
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
