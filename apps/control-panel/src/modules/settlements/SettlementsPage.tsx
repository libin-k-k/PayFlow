import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchSettlements } from '../../services/api'
import type { PaginationMeta, SettlementRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

const STATUS_FILTERS = ['ALL', 'PENDING', 'PROCESSING', 'SETTLED', 'FAILED'] as const

export function SettlementsPage() {
  const [statusFilter, setStatusFilter] = useState<(typeof STATUS_FILTERS)[number]>('ALL')
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<SettlementRecord[]>([])
  const [pagination, setPagination] = useState<PaginationMeta | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    let cancelled = false

    fetchSettlements({
      status: statusFilter === 'ALL' ? undefined : statusFilter,
      page,
      per_page: 25,
      signal: controller.signal,
    })
      .then((result) => {
        if (!cancelled) {
          setItems(result.items)
          setPagination(result.pagination)
          setErrorMessage(null)
        }
      })
      .catch((err) => {
        if (!cancelled && !controller.signal.aborted) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load settlements.')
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
  }, [page, statusFilter])

  return (
    <div className="pf-page">
      <PageHeader title="Settlements" description="Payout batches across merchants. Amounts are integer minor units." />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-filter-bar" role="group" aria-label="Settlement status filter">
        {STATUS_FILTERS.map((status) => (
          <button
            key={status}
            type="button"
            className={`pf-filter-chip ${statusFilter === status ? 'pf-filter-chip--active' : ''}`}
            onClick={() => {
              setIsLoading(true)
              setErrorMessage(null)
              setPage(1)
              setStatusFilter(status)
            }}
          >
            {status}
          </button>
        ))}
      </div>
      <div className="pf-card">
        {isLoading ? (
          <p className="pf-muted">Loading settlements...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">No settlement batches match this filter.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Batch</th>
                  <th>Merchant</th>
                  <th>Gross</th>
                  <th>Fee</th>
                  <th>Net</th>
                  <th>Status</th>
                  <th>Created</th>
                </tr>
              </thead>
              <tbody>
                {items.map((settlement) => (
                  <tr key={settlement.id}>
                    <td className="pf-mono">{settlement.batch_reference}</td>
                    <td className="pf-mono">{settlement.merchant_id}</td>
                    <td>{formatMinorAmount(settlement.gross_amount_minor, settlement.currency)}</td>
                    <td>{formatMinorAmount(settlement.fee_amount_minor, settlement.currency)}</td>
                    <td>{formatMinorAmount(settlement.net_amount_minor, settlement.currency)}</td>
                    <td>
                      <StatusBadge status={settlement.status} />
                    </td>
                    <td>{formatDateTime(settlement.created_at)}</td>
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
