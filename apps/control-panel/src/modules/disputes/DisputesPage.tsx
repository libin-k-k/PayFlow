import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { useAuth } from '../../hooks/useAuth'
import { fetchDisputes, resolveDispute } from '../../services/api'
import type { DisputeRecord, PaginationMeta } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

const STATUS_FILTERS = ['ALL', 'OPEN', 'UNDER_REVIEW', 'WON', 'LOST'] as const

export function DisputesPage() {
  const { hasPermission } = useAuth()
  const canManage = hasPermission('platform.disputes.manage')
  const [statusFilter, setStatusFilter] = useState<(typeof STATUS_FILTERS)[number]>('ALL')
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<DisputeRecord[]>([])
  const [pagination, setPagination] = useState<PaginationMeta | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [pending, setPending] = useState<{ id: string; status: 'UNDER_REVIEW' | 'WON' | 'LOST' } | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [reloadToken, setReloadToken] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    let cancelled = false

    fetchDisputes({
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
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load disputes.')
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
  }, [page, statusFilter, reloadToken])

  async function handleConfirm() {
    if (!pending) {
      return
    }
    setIsSaving(true)
    try {
      await resolveDispute(pending.id, { status: pending.status })
      setNotice(`Dispute marked ${pending.status}.`)
      setPending(null)
      setReloadToken((value) => value + 1)
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Failed to update dispute.')
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <div className="pf-page">
      <PageHeader title="Disputes" description="Chargeback cases across merchants. Resolution writes an audit log entry." />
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
      <div className="pf-filter-bar" role="group" aria-label="Dispute status filter">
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
          <p className="pf-muted">Loading disputes...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">No disputes match this filter.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Reference</th>
                  <th>Merchant</th>
                  <th>Amount</th>
                  <th>Reason</th>
                  <th>Status</th>
                  <th>Opened</th>
                  {canManage && <th>Action</th>}
                </tr>
              </thead>
              <tbody>
                {items.map((dispute) => (
                  <tr key={dispute.id}>
                    <td className="pf-mono">{dispute.dispute_reference}</td>
                    <td className="pf-mono">{dispute.merchant_id}</td>
                    <td>{formatMinorAmount(dispute.amount_minor, dispute.currency)}</td>
                    <td>{dispute.reason}</td>
                    <td>
                      <StatusBadge status={dispute.status} />
                    </td>
                    <td>{formatDateTime(dispute.created_at)}</td>
                    {canManage && (
                      <td>
                        {dispute.status === 'OPEN' || dispute.status === 'UNDER_REVIEW' ? (
                          <div className="pf-row-actions">
                            <button
                              type="button"
                              className="pf-btn pf-btn--ghost pf-btn--sm"
                              onClick={() => setPending({ id: dispute.id, status: 'UNDER_REVIEW' })}
                            >
                              Review
                            </button>
                            <button
                              type="button"
                              className="pf-btn pf-btn--sm"
                              onClick={() => setPending({ id: dispute.id, status: 'WON' })}
                            >
                              Won
                            </button>
                            <button
                              type="button"
                              className="pf-btn pf-btn--ghost pf-btn--sm"
                              onClick={() => setPending({ id: dispute.id, status: 'LOST' })}
                            >
                              Lost
                            </button>
                          </div>
                        ) : (
                          <span className="pf-muted">Closed</span>
                        )}
                      </td>
                    )}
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
      {pending && (
        <div className="pf-card">
          <p>
            Confirm dispute status {pending.status}. This action is recorded in the audit log.
          </p>
          <div className="pf-row-actions">
            <button type="button" className="pf-btn" disabled={isSaving} onClick={() => void handleConfirm()}>
              {isSaving ? 'Saving...' : 'Confirm'}
            </button>
            <button type="button" className="pf-btn pf-btn--ghost" disabled={isSaving} onClick={() => setPending(null)}>
              Cancel
            </button>
          </div>
        </div>
      )}
    </div>
  )
}
