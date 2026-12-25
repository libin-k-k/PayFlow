import { useState } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { evaluateRisk } from '../../services/api'
import type { RiskEvaluation } from '../../types'

export function RiskPage() {
  const [result, setResult] = useState<RiskEvaluation | null>(null)
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  async function handleEvaluate() {
    setIsSubmitting(true)
    setErrorMessage(null)
    try {
      const evaluation = await evaluateRisk({
        merchant_id: 'mch_01jpayflowacme0000000001',
        amount_minor: 10050,
        currency: 'INR',
        ip_address: '203.0.113.10',
        customer_email: 'risk-demo@acme.test',
      })
      setResult(evaluation)
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Risk evaluation failed.')
    } finally {
      setIsSubmitting(false)
    }
  }

  return (
    <div className="pf-page">
      <PageHeader
        title="Risk"
        description="Run an explainable risk evaluation against the Go risk engine."
      />
      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}
      <div className="pf-card">
        <button type="button" className="pf-btn pf-btn--primary" onClick={handleEvaluate} disabled={isSubmitting}>
          {isSubmitting ? 'Evaluating...' : 'Evaluate sample payment'}
        </button>
        {result && (
          <div className="pf-table-wrap">
            <table className="pf-table">
              <tbody>
                <tr>
                  <th>Decision</th>
                  <td>
                    <StatusBadge status={result.decision} />
                  </td>
                </tr>
                <tr>
                  <th>Score</th>
                  <td>{result.score}</td>
                </tr>
                <tr>
                  <th>Reasons</th>
                  <td>
                    {result.reasons.length === 0
                      ? 'No rules triggered'
                      : result.reasons.map((reason) => `${reason.code}: ${reason.detail}`).join('; ')}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  )
}
