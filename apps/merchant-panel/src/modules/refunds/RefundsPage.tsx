import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchRefunds } from '../../services/api'
import type { RefundRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

export function RefundsPage() {
  const [items, setItems] = useState<RefundRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchRefunds()
      .then((res) => {
        if (!cancelled) {
          setItems(res.items)
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load refunds.')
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
        title="Refunds"
        description="Review full and partial refunds posted against captured payments."
      />

      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}

      <div className="pf-card">
        {isLoading ? (
          <div className="pf-skeleton" />
        ) : items.length === 0 ? (
          <p className="pf-muted">No refunds found.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Refund Ref</th>
                  <th>Payment ID</th>
                  <th>Amount</th>
                  <th>Reason</th>
                  <th>Status</th>
                  <th>Processed</th>
                </tr>
              </thead>
              <tbody>
                {items.map((refund) => (
                  <tr key={refund.id}>
                    <td className="pf-mono">{refund.refund_reference}</td>
                    <td className="pf-mono">{refund.payment_id}</td>
                    <td className="pf-amount">
                      {formatMinorAmount(refund.amount_minor, refund.currency)}
                    </td>
                    <td>{refund.reason ?? '-'}</td>
                    <td>
                      <StatusBadge status={refund.status} />
                    </td>
                    <td>{formatDateTime(refund.processed_at ?? refund.created_at)}</td>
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
