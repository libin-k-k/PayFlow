import { PageHeader } from '../../components/PageHeader'

const METRICS = [
  { label: 'Gross Volume (24h)', value: '$0.00' },
  { label: 'Successful Payments', value: '0' },
  { label: 'Pending Settlements', value: '$0.00' },
  { label: 'Open Disputes', value: '0' },
]

export function DashboardPage() {
  return (
    <div>
      <PageHeader
        title="Merchant Dashboard"
        description="Overview of payment volume, settlement activity, and account health."
      />
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {METRICS.map((metric) => (
          <div
            key={metric.label}
            className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs"
          >
            <p className="text-xs font-medium uppercase tracking-wide text-slate-500">
              {metric.label}
            </p>
            <p className="mt-2 text-2xl font-semibold text-slate-900">{metric.value}</p>
          </div>
        ))}
      </div>
    </div>
  )
}
