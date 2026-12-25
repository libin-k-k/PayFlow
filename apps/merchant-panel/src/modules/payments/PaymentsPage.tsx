import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchPayments } from '../../services/api'
import type { PaymentRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

const STATUS_FILTERS = ['ALL', 'CAPTURED', 'AUTHORIZED', 'PENDING', 'FAILED']

export function PaymentsPage() {
  const [statusFilter, setStatusFilter] = useState('ALL')
  const [items, setItems] = useState<PaymentRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false

    fetchPayments(statusFilter)
      .then((res) => {
        if (!cancelled) {
          setItems(res.items)
          setErrorMessage(null)
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load payments.')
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
  }, [statusFilter])

  return (
    <div className="pf-page">
      <PageHeader
        title="Payments"
        description="Inspect payment attempts, provider references, and authoritative lifecycle states."
      />

      <div className="pf-filter-bar" role="group" aria-label="Filter payments by status">
        {STATUS_FILTERS.map((status) => (
          <button
            key={status}
            type="button"
            className={`pf-filter-chip ${statusFilter === status ? 'pf-filter-chip--active' : ''}`}
            onClick={() => {
              setIsLoading(true)
              setErrorMessage(null)
              setStatusFilter(status)
            }}
          >
            {status}
          </button>
        ))}
      </div>

      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}

      <div className="pf-card">
        {isLoading ? (
          <div className="pf-skeleton" />
        ) : items.length === 0 ? (
          <p className="pf-muted">No payments found for this filter.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Payment Ref</th>
                  <th>Order ID</th>
                  <th>Customer</th>
                  <th>Method</th>
                  <th>Provider</th>
                  <th>Amount</th>
                  <th>Fee</th>
                  <th>Status</th>
                  <th>Created</th>
                </tr>
              </thead>
              <tbody>
                {items.map((payment) => (
                  <tr key={payment.id}>
                    <td className="pf-mono">{payment.payment_reference}</td>
                    <td className="pf-mono">{payment.merchant_order_id ?? '-'}</td>
                    <td>{payment.customer_email ?? '-'}</td>
                    <td>{payment.payment_method}</td>
                    <td className="pf-mono">{payment.provider_name}</td>
                    <td className="pf-amount">
                      {formatMinorAmount(payment.amount_minor, payment.currency)}
                    </td>
                    <td className="pf-amount">
                      {formatMinorAmount(payment.fee_minor, payment.currency)}
                    </td>
                    <td>
                      <StatusBadge status={payment.status} />
                    </td>
                    <td>{formatDateTime(payment.created_at)}</td>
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
