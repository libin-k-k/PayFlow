import { useEffect, useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import {
  fetchLedgerBalance,
  fetchLedgerEntries,
  fetchReconciliationRuns,
} from '../../services/api'
import type { LedgerBalance, LedgerEntryRecord, ReconciliationRunRecord } from '../../types'
import { formatDateTime, formatMinorAmount } from '../../utils/format'

export function ReportsPage() {
  const [balance, setBalance] = useState<LedgerBalance | null>(null)
  const [entries, setEntries] = useState<LedgerEntryRecord[]>([])
  const [runs, setRuns] = useState<ReconciliationRunRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false

    Promise.all([fetchLedgerBalance(), fetchLedgerEntries(), fetchReconciliationRuns()])
      .then(([balanceResult, entriesResult, runsResult]) => {
        if (!cancelled) {
          setBalance(balanceResult)
          setEntries(entriesResult.items)
          setRuns(runsResult.items)
        }
      })
      .catch((err) => {
        if (!cancelled) {
          setErrorMessage(err instanceof Error ? err.message : 'Failed to load reports.')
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
        title="Reports"
        description="Authoritative ledger balance, journal lines, and reconciliation runs."
      />

      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}

      {isLoading ? (
        <div className="pf-card">
          <div className="pf-skeleton" />
        </div>
      ) : (
        <>
          <div className="pf-metrics-grid">
            <div className="pf-card pf-metric-card">
              <p className="pf-metric-label">Available Balance</p>
              <p className="pf-metric-value">
                {formatMinorAmount(balance?.available_balance_minor ?? 0, balance?.currency ?? 'INR')}
              </p>
              <p className="pf-metric-sub">Recomputed from immutable ledger entries</p>
            </div>
            <div className="pf-card pf-metric-card">
              <p className="pf-metric-label">Ledger Credits</p>
              <p className="pf-metric-value">
                {formatMinorAmount(balance?.credits_minor ?? 0, balance?.currency ?? 'INR')}
              </p>
              <p className="pf-metric-sub">Merchant payable credits</p>
            </div>
            <div className="pf-card pf-metric-card">
              <p className="pf-metric-label">Ledger Debits</p>
              <p className="pf-metric-value">
                {formatMinorAmount(balance?.debits_minor ?? 0, balance?.currency ?? 'INR')}
              </p>
              <p className="pf-metric-sub">Refunds and settlement payouts</p>
            </div>
          </div>

          <div className="pf-card">
            <h2 className="pf-section-title">Ledger Entries</h2>
            {entries.length === 0 ? (
              <p className="pf-muted">No ledger entries posted yet.</p>
            ) : (
              <div className="pf-table-wrap">
                <table className="pf-table">
                  <thead>
                    <tr>
                      <th>Account</th>
                      <th>Direction</th>
                      <th>Amount</th>
                      <th>Reference</th>
                      <th>Posted</th>
                    </tr>
                  </thead>
                  <tbody>
                    {entries.map((entry) => (
                      <tr key={entry.id}>
                        <td>
                          <div>{entry.account_name ?? '-'}</div>
                          <div className="pf-mono">{entry.account_code ?? '-'}</div>
                        </td>
                        <td>
                          <StatusBadge status={entry.direction} />
                        </td>
                        <td className="pf-amount">
                          {formatMinorAmount(entry.amount_minor, entry.currency)}
                        </td>
                        <td className="pf-mono">{entry.reference_type ?? '-'}</td>
                        <td>{formatDateTime(entry.created_at)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>

          <div className="pf-card">
            <h2 className="pf-section-title">Reconciliation Runs</h2>
            {runs.length === 0 ? (
              <p className="pf-muted">No reconciliation runs found.</p>
            ) : (
              <div className="pf-table-wrap">
                <table className="pf-table">
                  <thead>
                    <tr>
                      <th>Provider</th>
                      <th>Matched</th>
                      <th>Mismatched</th>
                      <th>Missing</th>
                      <th>Status</th>
                      <th>Executed</th>
                    </tr>
                  </thead>
                  <tbody>
                    {runs.map((run) => (
                      <tr key={run.id}>
                        <td className="pf-mono">{run.provider_name}</td>
                        <td>{run.matched_count}</td>
                        <td>{run.mismatched_count}</td>
                        <td>{run.missing_in_provider_count + run.missing_in_payflow_count}</td>
                        <td>
                          <StatusBadge status={run.status} />
                        </td>
                        <td>{formatDateTime(run.executed_at)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        </>
      )}
    </div>
  )
}
