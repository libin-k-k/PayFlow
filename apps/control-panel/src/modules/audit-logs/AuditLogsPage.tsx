import { PageHeader } from '../../components/PageHeader'

export function AuditLogsPage() {
  return (
    <div>
      <PageHeader title="Audit Logs" description="Immutable log of operator actions and configuration changes." />
      <div className="rounded-xl border border-dashed border-slate-800 bg-slate-900 p-8 text-sm text-slate-400">
        Audit Logs module scaffolded.
      </div>
    </div>
  )
}
