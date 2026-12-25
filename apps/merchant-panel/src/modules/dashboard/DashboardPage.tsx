import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchDashboard } from '../../services/api'
import type { DashboardData } from '../../types'
import { formatBasisPoints, formatDateTime, formatMinorAmount } from '../../utils/format'

export function DashboardPage() {
  const [data, setData] = useState<DashboardData | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchDashboard()
      .then((result) => {
        if (!cancelled) {
          setData(result)
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load dashboard.')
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
        title="Merchant Dashboard"
        description="Live overview of captured payment volume, pending settlements, and recent activity."
      />

      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}

      {isLoading || !data ? (
        <div className="pf-metrics-grid">
          {[1, 2, 3, 4].map((item) => (
            <div key={item} className="pf-card pf-metric-card">
              <div className="pf-skeleton" />
            </div>
          ))}
        </div>
      ) : (
        <>
          <div className="pf-metrics-grid">
            <div className="pf-card pf-metric-card">
              <p className="pf-metric-label">Captured Volume</p>
              <p className="pf-metric-value">
                {formatMinorAmount(data.metrics.gross_volume_minor, data.currency)}
              </p>
              <p className="pf-metric-sub">Captured payment volume from MySQL</p>
            </div>
            <div className="pf-card pf-metric-card">
              <p className="pf-metric-label">Captured Payments</p>
              <p className="pf-metric-value">{data.metrics.captured_payments_count}</p>
              <p className="pf-metric-sub">Out of {data.metrics.total_payments_count} total attempts</p>
            </div>
            <div className="pf-card pf-metric-card">
              <p className="pf-metric-label">Pending Settlements</p>
              <p className="pf-metric-value">
                {formatMinorAmount(data.metrics.pending_settlement_minor, data.currency)}
              </p>
              <p className="pf-metric-sub">Net payable after platform fees</p>
            </div>
            <div className="pf-card pf-metric-card">
              <p className="pf-metric-label">Capture Success Rate</p>
              <p className="pf-metric-value">{formatBasisPoints(data.metrics.success_rate_bps)}</p>
              <p className="pf-metric-sub">Across all seeded payment methods</p>
            </div>
          </div>

          <div className="pf-card">
            <div className="pf-section-header">
              <h2 className="pf-section-title">Recent Payments</h2>
              <Link to="/payments" className="pf-btn pf-btn--secondary pf-btn--sm">
                View all payments
              </Link>
            </div>

            <div className="pf-table-wrap">
              <table className="pf-table">
                <thead>
                  <tr>
                    <th>Reference</th>
                    <th>Order</th>
                    <th>Method</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Created</th>
                  </tr>
                </thead>
                <tbody>
                  {data.recent_payments.map((payment) => (
                    <tr key={payment.id}>
                      <td className="pf-mono">{payment.payment_reference}</td>
                      <td className="pf-mono">{payment.merchant_order_id ?? '-'}</td>
                      <td>{payment.payment_method}</td>
                      <td className="pf-amount">
                        {formatMinorAmount(payment.amount_minor, payment.currency)}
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
          </div>
        </>
      )}
    </div>
  )
}
