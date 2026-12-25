import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { useAuth } from '../../hooks/useAuth'
import { fetchMerchants, fetchPayments } from '../../services/api'

interface DashboardMetric {
  label: string
  value: string
  hint: string
}

export function DashboardPage() {
  const { hasPermission } = useAuth()
  const canViewMerchants = hasPermission('platform.merchants.view')
  const canViewPayments = hasPermission('platform.payments.view')
  const [metrics, setMetrics] = useState<DashboardMetric[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    let cancelled = false

    async function loadTotals(): Promise<DashboardMetric[]> {
      const next: DashboardMetric[] = []

      if (canViewMerchants) {
        const merchants = await fetchMerchants({ per_page: 1, signal: controller.signal })
        const active = await fetchMerchants({
          status: 'ACTIVE',
          per_page: 1,
          signal: controller.signal,
        })
        next.push({
          label: 'Merchants',
          value: String(merchants.pagination.total),
          hint: `${active.pagination.total} currently ACTIVE`,
        })
      }

      if (canViewPayments) {
        const payments = await fetchPayments({ per_page: 1, signal: controller.signal })
        const captured = await fetchPayments({
          status: 'CAPTURED',
          per_page: 1,
          signal: controller.signal,
        })
        next.push({
          label: 'Payments',
          value: String(payments.pagination.total),
          hint: `${captured.pagination.total} CAPTURED`,
        })
      }

      return next
    }

    loadTotals()
      .then((next) => {
        if (!cancelled) {
          setMetrics(next)
          setErrorMessage(null)
        }
      })
      .catch((err) => {
        if (!cancelled && !controller.signal.aborted) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load dashboard totals.')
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
  }, [canViewMerchants, canViewPayments])

  return (
    <div className="pf-page">
      <PageHeader
        title="Control Center"
        description="Live merchant and payment totals from the admin API. Provider health is on the System Health page."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      {isLoading ? (
        <div className="pf-card">
          <p className="pf-muted">Loading platform totals...</p>
        </div>
      ) : metrics.length === 0 ? (
        <div className="pf-card pf-card--empty">
          Your role can open this console, but it does not include merchant or payment list access.
        </div>
      ) : (
        <div className="pf-metrics-grid">
          {metrics.map((metric) => (
            <div key={metric.label} className="pf-card pf-metric-card">
              <p className="pf-metric-label">{metric.label}</p>
              <p className="pf-metric-value">{metric.value}</p>
              <p className="pf-metric-sub">{metric.hint}</p>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}
