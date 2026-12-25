import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchDisputes } from '../../services/api'
import type { DisputeRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

export function DisputesPage() {
  const [items, setItems] = useState<DisputeRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchDisputes()
      .then((res) => {
        if (!cancelled) {
          setItems(res.items)
        }
      })
      .catch((err) => {
        if (!cancelled) {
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
    }
  }, [])

  return (
    <div className="pf-page">
      <PageHeader
        title="Disputes"
        description="Track chargeback cases opened against captured payments."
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
          <p className="pf-muted">No disputes found.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Dispute Ref</th>
                  <th>Payment ID</th>
                  <th>Amount</th>
                  <th>Reason</th>
                  <th>Status</th>
                  <th>Opened</th>
                </tr>
              </thead>
              <tbody>
                {items.map((dispute) => (
                  <tr key={dispute.id}>
                    <td className="pf-mono">{dispute.dispute_reference}</td>
                    <td className="pf-mono">{dispute.payment_id}</td>
                    <td className="pf-amount">
                      {formatMinorAmount(dispute.amount_minor, dispute.currency)}
                    </td>
                    <td>{dispute.reason}</td>
                    <td>
                      <StatusBadge status={dispute.status} />
                    </td>
                    <td>{formatDateTime(dispute.created_at)}</td>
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
