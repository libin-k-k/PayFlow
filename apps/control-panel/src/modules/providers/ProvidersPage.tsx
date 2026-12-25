import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchProviderStatus } from '../../services/api'

export function ProvidersPage() {
  const [providers, setProviders] = useState<Array<[string, string]>>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchProviderStatus()
      .then((result) => {
        if (!cancelled) {
          setProviders(Object.entries(result.providers))
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load provider status.')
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
        title="Providers"
        description="Live circuit breaker state for simulated acquiring connectors."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-card">
        {isLoading ? (
          <p className="pf-muted">Loading provider circuit breakers...</p>
        ) : providers.length === 0 ? (
          <p className="pf-muted">No providers reported.</p>
        ) : (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <thead>
                <tr>
                  <th>Provider</th>
                  <th>Circuit State</th>
                </tr>
              </thead>
              <tbody>
                {providers.map(([name, state]) => (
                  <tr key={name}>
                    <td className="pf-mono">{name}</td>
                    <td>
                      <StatusBadge status={state} />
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
