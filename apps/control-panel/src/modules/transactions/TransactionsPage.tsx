import { useCallback, useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchPayments } from '../../services/api'
import type { PaginationMeta, PaymentRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

const STATUS_FILTERS = ['ALL', 'CREATED', 'PROCESSING', 'CAPTURED', 'FAILED', 'UNKNOWN'] as const

export function TransactionsPage() {
  const [statusFilter, setStatusFilter] = useState<(typeof STATUS_FILTERS)[number]>('ALL')
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<PaymentRecord[]>([])
  const [pagination, setPagination] = useState<PaginationMeta | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  const load = useCallback(
    async (signal?: AbortSignal) => {
      try {
        const result = await fetchPayments({
          status: statusFilter === 'ALL' ? undefined : statusFilter,
          page,
          per_page: 25,
          signal,
        })
        setItems(result.items)
        setPagination(result.pagination)
        setErrorMessage(null)
      } catch (err) {
        if (signal?.aborted) {
          return
        }
        setErrorMessage(err instanceof Error ? err.message : 'Failed to load payments.')
      } finally {
        if (!signal?.aborted) {
          setIsLoading(false)
        }
      }
    },
    [page, statusFilter],
  )

  useEffect(() => {
    const controller = new AbortController()
    void load(controller.signal)
    return () => controller.abort()
  }, [load])

  return (
    <div className="pf-page">
      <PageHeader
        title="Transactions"
        description="Platform-wide payment activity. Amounts are shown from integer minor units."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-filter-bar" role="group" aria-label="Payment status filter">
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
          <p className="pf-muted">Loading payments...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">No payments match this filter.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Reference</th>
                  <th>Merchant</th>
                  <th>Amount</th>
                  <th>Status</th>
                  <th>Method</th>
                  <th>Provider</th>
                  <th>Created</th>
                </tr>
              </thead>
              <tbody>
                {items.map((payment) => (
                  <tr key={payment.id}>
                    <td className="pf-mono">{payment.payment_reference}</td>
                    <td className="pf-mono">{payment.merchant_id}</td>
                    <td>{formatMinorAmount(payment.amount_minor, payment.currency)}</td>
                    <td>
                      <StatusBadge status={payment.status} />
                    </td>
                    <td>{payment.payment_method}</td>
                    <td className="pf-mono">{payment.provider_name}</td>
                    <td>{formatDateTime(payment.created_at)}</td>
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
              Page {pagination.current_page} of {pagination.last_page} ({pagination.total} payments)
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
