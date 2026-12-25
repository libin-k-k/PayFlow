import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { useAuth } from '../../hooks/useAuth'
import { fetchMerchants, updateMerchantStatus } from '../../services/api'
import type { MerchantRecord, PaginationMeta } from '../../types'
import { formatDateTime } from '../../utils/format'

const STATUS_FILTERS = ['ALL', 'ACTIVE', 'SUSPENDED'] as const

export function MerchantsPage() {
  const { hasPermission } = useAuth()
  const canManage = hasPermission('platform.merchants.manage')
  const [statusFilter, setStatusFilter] = useState<(typeof STATUS_FILTERS)[number]>('ALL')
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<MerchantRecord[]>([])
  const [pagination, setPagination] = useState<PaginationMeta | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [editingId, setEditingId] = useState<string | null>(null)
  const [nextStatus, setNextStatus] = useState<'ACTIVE' | 'SUSPENDED'>('SUSPENDED')
  const [reason, setReason] = useState('')
  const [validationError, setValidationError] = useState<string | null>(null)
  const [pendingConfirm, setPendingConfirm] = useState(false)
  const [isSaving, setIsSaving] = useState(false)

  const load = useCallback(
    async (signal?: AbortSignal) => {
      try {
        const result = await fetchMerchants({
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
        setErrorMessage(err instanceof Error ? err.message : 'Failed to load merchants.')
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

  function startEdit(merchant: MerchantRecord) {
    setEditingId(merchant.id)
    setNextStatus(merchant.status === 'ACTIVE' ? 'SUSPENDED' : 'ACTIVE')
    setReason('')
    setValidationError(null)
    setPendingConfirm(false)
    setNotice(null)
  }

  function handlePrepare(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (reason.trim().length < 3) {
      setValidationError('Reason must be at least 3 characters.')
      return
    }
    setValidationError(null)
    setPendingConfirm(true)
  }

  async function handleConfirm() {
    if (!editingId) {
      return
    }
    setIsSaving(true)
    setErrorMessage(null)
    try {
      const updated = await updateMerchantStatus(editingId, {
        status: nextStatus,
        reason: reason.trim(),
      })
      setItems((current) => current.map((item) => (item.id === updated.id ? updated : item)))
      setNotice(`Merchant ${updated.code} is now ${updated.status}.`)
      setEditingId(null)
      setPendingConfirm(false)
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Unable to update merchant status.')
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <div className="pf-page">
      <PageHeader
        title="Merchants"
        description="Review merchant accounts and change status with an audited reason."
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
      <div className="pf-filter-bar" role="group" aria-label="Merchant status filter">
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
          <p className="pf-muted">Loading merchants...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">No merchants match this filter.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Business</th>
                  <th>Status</th>
                  <th>KYC</th>
                  <th>Currency</th>
                  <th>Created</th>
                  {canManage && <th>Action</th>}
                </tr>
              </thead>
              <tbody>
                {items.map((merchant) => (
                  <tr key={merchant.id}>
                    <td className="pf-mono">{merchant.code}</td>
                    <td>{merchant.business_name}</td>
                    <td>
                      <StatusBadge status={merchant.status} />
                    </td>
                    <td>
                      <StatusBadge status={merchant.kyc_status} />
                    </td>
                    <td className="pf-mono">{merchant.currency}</td>
                    <td>{formatDateTime(merchant.created_at)}</td>
                    {canManage && (
                      <td>
                        <button
                          type="button"
                          className="pf-btn pf-btn--ghost pf-btn--sm"
                          onClick={() => startEdit(merchant)}
                        >
                          Change status
                        </button>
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
                setErrorMessage(null)
                setPage((current) => Math.max(1, current - 1))
              }}
            >
              Previous
            </button>
            <p className="pf-muted">
              Page {pagination.current_page} of {pagination.last_page} ({pagination.total} merchants)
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
      {canManage && editingId && (
        <div className="pf-card">
          <h2 className="pf-section-title">Change merchant status</h2>
          <form className="pf-form pf-status-form" onSubmit={handlePrepare} noValidate>
            {validationError && (
              <div className="pf-alert pf-alert--error" role="alert">
                {validationError}
              </div>
            )}
            <div className="pf-field">
              <label htmlFor="merchant-next-status" className="pf-label">
                New status
              </label>
              <select
                id="merchant-next-status"
                className="pf-input"
                value={nextStatus}
                disabled={isSaving || pendingConfirm}
                onChange={(event) => setNextStatus(event.target.value as 'ACTIVE' | 'SUSPENDED')}
              >
                <option value="ACTIVE">ACTIVE</option>
                <option value="SUSPENDED">SUSPENDED</option>
              </select>
            </div>
            <div className="pf-field">
              <label htmlFor="merchant-status-reason" className="pf-label">
                Reason
              </label>
              <input
                id="merchant-status-reason"
                className="pf-input"
                value={reason}
                maxLength={255}
                disabled={isSaving || pendingConfirm}
                onChange={(event) => setReason(event.target.value)}
                required
              />
            </div>
            {pendingConfirm ? (
              <div className="pf-row-actions">
                <button
                  type="button"
                  className="pf-btn pf-btn--danger"
                  disabled={isSaving}
                  onClick={() => void handleConfirm()}
                >
                  {isSaving ? 'Saving...' : `Confirm ${nextStatus}`}
                </button>
                <button
                  type="button"
                  className="pf-btn pf-btn--ghost"
                  disabled={isSaving}
                  onClick={() => setPendingConfirm(false)}
                >
                  Back
                </button>
              </div>
            ) : (
              <div className="pf-row-actions">
                <button type="submit" className="pf-btn pf-btn--primary">
                  Review change
                </button>
                <button
                  type="button"
                  className="pf-btn pf-btn--ghost"
                  onClick={() => setEditingId(null)}
                >
                  Cancel
                </button>
              </div>
            )}
          </form>
        </div>
      )}
    </div>
  )
}
