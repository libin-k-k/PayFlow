import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchSettlements } from '../../services/api'
import type { SettlementRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

export function SettlementsPage() {
  const [items, setItems] = useState<SettlementRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchSettlements()
      .then((res) => {
        if (!cancelled) {
          setItems(res.items)
        }
      })
      .catch((err) => {
        if (!cancelled) {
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
    }
  }, [])

  return (
    <div className="pf-page">
      <PageHeader
        title="Settlements"
        description="Settlement batches, platform fee deductions, and simulated bank payout references."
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
          <p className="pf-muted">No settlement batches found.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Batch Reference</th>
                  <th>Gross</th>
                  <th>Platform Fee</th>
                  <th>Net Payout</th>
                  <th>Payout Ref</th>
                  <th>Status</th>
                  <th>Settled At</th>
                </tr>
              </thead>
              <tbody>
                {items.map((settlement) => (
                  <tr key={settlement.id}>
                    <td className="pf-mono">{settlement.batch_reference}</td>
                    <td className="pf-amount">
                      {formatMinorAmount(settlement.gross_amount_minor, settlement.currency)}
                    </td>
                    <td className="pf-amount">
                      {formatMinorAmount(settlement.fee_amount_minor, settlement.currency)}
                    </td>
                    <td className="pf-amount">
                      {formatMinorAmount(settlement.net_amount_minor, settlement.currency)}
                    </td>
                    <td className="pf-mono">{settlement.payout_reference ?? '-'}</td>
                    <td>
                      <StatusBadge status={settlement.status} />
                    </td>
                    <td>{formatDateTime(settlement.settled_at)}</td>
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
