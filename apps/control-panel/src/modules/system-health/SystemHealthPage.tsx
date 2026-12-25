import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import {
  fetchCoreHealth,
  fetchOrchestratorHealth,
  fetchRiskHealth,
  fetchWebhookHealth,
} from '../../services/api'
import type { ServiceHealth } from '../../types'

interface HealthRow {
  name: string
  url: string
  health: ServiceHealth | null
  error: string | null
}

export function SystemHealthPage() {
  const [rows, setRows] = useState<HealthRow[]>([])
  const [isLoading, setIsLoading] = useState(true)

  useEffect(() => {
    let cancelled = false

    const checks: Array<{ name: string; url: string; load: () => Promise<ServiceHealth> }> = [
      { name: 'Laravel Core', url: 'http://localhost:8000/api/v1/health', load: fetchCoreHealth },
      { name: 'Payment Orchestrator', url: 'http://localhost:8081/health', load: fetchOrchestratorHealth },
      { name: 'Webhook Engine', url: 'http://localhost:8082/health', load: fetchWebhookHealth },
      { name: 'Risk Engine', url: 'http://localhost:8083/health', load: fetchRiskHealth },
    ]

    Promise.all(
      checks.map(async (check) => {
        try {
          const health = await check.load()
          return { name: check.name, url: check.url, health, error: null }
        } catch (err) {
          return {
            name: check.name,
            url: check.url,
            health: null,
            error: err instanceof Error ? err.message : 'Health check failed',
          }
        }
      }),
    ).then((result) => {
      if (!cancelled) {
        setRows(result)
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
        title="System Health"
        description="Live status of Laravel Core, Payment Orchestrator, Webhook Engine, and Risk Engine."
      />
      <div className="pf-card">
        {isLoading ? (
          <p className="pf-muted">Checking service health...</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Service</th>
                  <th>Endpoint</th>
                  <th>Status</th>
                  <th>Timestamp</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.name}>
                    <td>{row.name}</td>
                    <td className="pf-mono">{row.url}</td>
                    <td>
                      <StatusBadge status={row.health?.status === 'ok' ? 'ONLINE' : 'OFFLINE'} />
                    </td>
                    <td>{row.health?.timestamp ?? row.error ?? '-'}</td>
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
