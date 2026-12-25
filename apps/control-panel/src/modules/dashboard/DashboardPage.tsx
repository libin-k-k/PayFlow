import { PageHeader } from '../../components/PageHeader'

const METRICS = [
  { label: 'Active Merchants', value: '0' },
  { label: 'Platform TPS', value: '0.0' },
  { label: 'Pending KYC Reviews', value: '0' },
  { label: 'Risk Flags (24h)', value: '0' },
]

export function DashboardPage() {
  return (
    <div>
      <PageHeader
        title="Control Center"
        description="Global platform telemetry across merchants, routing providers, risk, and settlements."
      />
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {METRICS.map((metric) => (
          <div
            key={metric.label}
            className="rounded-xl border border-slate-800 bg-slate-900 p-5"
          >
            <p className="text-xs font-medium uppercase tracking-wide text-slate-400">
              {metric.label}
            </p>
            <p className="mt-2 text-2xl font-semibold text-white">{metric.value}</p>
          </div>
        ))}
      </div>
    </div>
  )
}
