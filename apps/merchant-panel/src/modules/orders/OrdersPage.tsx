import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchOrders } from '../../services/api'
import type { OrderRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

export function OrdersPage() {
  const [items, setItems] = useState<OrderRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchOrders()
      .then((res) => {
        if (!cancelled) {
          setItems(res.items)
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load orders.')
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
        title="Orders"
        description="Track merchant orders linked to payment attempts."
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
          <p className="pf-muted">No orders found.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Merchant Order ID</th>
                  <th>Description</th>
                  <th>Customer</th>
                  <th>Amount</th>
                  <th>Status</th>
                  <th>Created</th>
                </tr>
              </thead>
              <tbody>
                {items.map((order) => (
                  <tr key={order.id}>
                    <td className="pf-mono">{order.merchant_order_id}</td>
                    <td>{order.description ?? '-'}</td>
                    <td>{order.customer_email ?? '-'}</td>
                    <td className="pf-amount">
                      {formatMinorAmount(order.amount_minor, order.currency)}
                    </td>
                    <td>
                      <StatusBadge status={order.status} />
                    </td>
                    <td>{formatDateTime(order.created_at)}</td>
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
