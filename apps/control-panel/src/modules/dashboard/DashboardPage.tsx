import { PageHeader } from '../../components/PageHeader'

const METRICS = [
  { label: 'Active Merchants', value: '0', hint: 'Onboarded platform merchants' },
  { label: 'Platform TPS', value: '0.0', hint: 'Current processing throughput' },
  { label: 'Pending KYC Reviews', value: '0', hint: 'Awaiting compliance review' },
  { label: 'Risk Flags (24h)', value: '0', hint: 'Manual review or reject decisions' },
]

export function DashboardPage() {
  return (
    <div className="pf-page">
      <PageHeader
        title="Control Center"
        description="Global platform telemetry across merchants, routing providers, risk, and settlements."
      />
      <div className="pf-metrics-grid">
        {METRICS.map((metric) => (
          <div key={metric.label} className="pf-card pf-metric-card">
            <p className="pf-metric-label">{metric.label}</p>
            <p className="pf-metric-value">{metric.value}</p>
            <p className="pf-metric-sub">{metric.hint}</p>
          </div>
        ))}
      </div>
    </div>
  )
}
