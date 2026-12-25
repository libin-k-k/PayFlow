import { useEffect, useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { useAuth } from '../../hooks/useAuth'
import { fetchKycMerchants, updateMerchantKyc } from '../../services/api'
import type { MerchantRecord, PaginationMeta } from '../../types'
import { formatDateTime } from '../../utils/format'

const KYC_FILTERS = ['ALL', 'PENDING', 'UNDER_REVIEW', 'VERIFIED', 'REJECTED'] as const
const KYC_STATUSES = ['PENDING', 'UNDER_REVIEW', 'VERIFIED', 'REJECTED'] as const

export function KycPage() {
  const { hasPermission } = useAuth()
  const canManage = hasPermission('platform.kyc.manage')
  const [statusFilter, setStatusFilter] = useState<(typeof KYC_FILTERS)[number]>('ALL')
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<MerchantRecord[]>([])
  const [pagination, setPagination] = useState<PaginationMeta | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [editingId, setEditingId] = useState<string | null>(null)
  const [nextStatus, setNextStatus] = useState<(typeof KYC_STATUSES)[number]>('UNDER_REVIEW')
  const [reason, setReason] = useState('')
  const [validationError, setValidationError] = useState<string | null>(null)
  const [pendingConfirm, setPendingConfirm] = useState(false)
  const [isSaving, setIsSaving] = useState(false)
  const [reloadToken, setReloadToken] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    let cancelled = false

    fetchKycMerchants({
      kyc_status: statusFilter === 'ALL' ? undefined : statusFilter,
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
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load KYC cases.')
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

  function startEdit(merchant: MerchantRecord) {
    setEditingId(merchant.id)
    setNextStatus(merchant.kyc_status === 'VERIFIED' ? 'UNDER_REVIEW' : 'VERIFIED')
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
    try {
      await updateMerchantKyc(editingId, { kyc_status: nextStatus, reason: reason.trim() })
      setNotice(`KYC status updated to ${nextStatus}.`)
      setEditingId(null)
      setPendingConfirm(false)
      setReloadToken((value) => value + 1)
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Failed to update KYC status.')
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <div className="pf-page">
      <PageHeader title="KYC / KYB" description="Review merchant verification status and record the decision with a reason." />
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
      <div className="pf-filter-bar" role="group" aria-label="KYC status filter">
        {KYC_FILTERS.map((status) => (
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
          <p className="pf-muted">Loading KYC cases...</p>
        ) : items.length === 0 ? (
          <p className="pf-muted">No merchants match this KYC filter.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Merchant</th>
                  <th>Code</th>
                  <th>Account</th>
                  <th>KYC</th>
                  <th>Created</th>
                  {canManage && <th>Action</th>}
                </tr>
              </thead>
              <tbody>
                {items.map((merchant) => (
                  <tr key={merchant.id}>
                    <td>{merchant.business_name}</td>
                    <td className="pf-mono">{merchant.code}</td>
                    <td>
                      <StatusBadge status={merchant.status} />
                    </td>
                    <td>
                      <StatusBadge status={merchant.kyc_status} />
                    </td>
                    <td>{formatDateTime(merchant.created_at)}</td>
                    {canManage && (
                      <td>
                        <button type="button" className="pf-btn pf-btn--ghost pf-btn--sm" onClick={() => startEdit(merchant)}>
                          Review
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
      {editingId && (
        <div className="pf-card">
          <h2 className="pf-section-title">Update KYC status</h2>
          {!pendingConfirm ? (
            <form className="pf-form pf-status-form" onSubmit={handlePrepare}>
              <div className="pf-field">
                <label htmlFor="kyc-next-status" className="pf-label">
                  KYC status
                </label>
                <select
                  id="kyc-next-status"
                  value={nextStatus}
                  onChange={(event) => setNextStatus(event.target.value as (typeof KYC_STATUSES)[number])}
                >
                  {KYC_STATUSES.map((status) => (
                    <option key={status} value={status}>
                      {status}
                    </option>
                  ))}
                </select>
              </div>
              <div className="pf-field">
                <label htmlFor="kyc-reason" className="pf-label">
                  Reason
                </label>
                <input id="kyc-reason" value={reason} onChange={(event) => setReason(event.target.value)} maxLength={255} />
              </div>
              {validationError && (
                <div className="pf-alert pf-alert--error" role="alert">
                  {validationError}
                </div>
              )}
              <div className="pf-row-actions">
                <button type="submit" className="pf-btn pf-btn--primary">
                  Review change
                </button>
                <button type="button" className="pf-btn pf-btn--ghost" onClick={() => setEditingId(null)}>
                  Cancel
                </button>
              </div>
            </form>
          ) : (
            <div>
              <p>
                Confirm KYC change to {nextStatus}. This writes an audit log entry.
              </p>
              <div className="pf-row-actions">
                <button type="button" className="pf-btn pf-btn--danger" disabled={isSaving} onClick={() => void handleConfirm()}>
                  {isSaving ? 'Saving...' : 'Confirm update'}
                </button>
                <button type="button" className="pf-btn pf-btn--ghost" disabled={isSaving} onClick={() => setPendingConfirm(false)}>
                  Back
                </button>
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
