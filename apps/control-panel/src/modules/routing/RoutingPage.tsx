import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchRoutingPlan } from '../../services/api'
import type { RoutingPlanResponse } from '../../types'

export function RoutingPage() {
  const [routes, setRoutes] = useState<RoutingPlanResponse['routes']>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchRoutingPlan()
      .then((result) => {
        if (!cancelled) {
          setRoutes(result.routes ?? [])
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load routing plan.')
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
        title="Routing"
        description="Live failover order from the payment orchestrator. Preferred providers are tried first when healthy."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-card">
        {isLoading ? (
          <p className="pf-muted">Loading routing plan...</p>
        ) : routes.length === 0 ? (
          <p className="pf-muted">No providers reported.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Priority</th>
                  <th>Provider</th>
                  <th>Methods</th>
                  <th>Circuit</th>
                </tr>
              </thead>
              <tbody>
                {routes.map((route) => (
                  <tr key={route.name}>
                    <td>{route.priority}</td>
                    <td className="pf-mono">{route.name}</td>
                    <td>{route.methods.join(', ')}</td>
                    <td>
                      <StatusBadge status={route.circuit} />
                    </td>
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
