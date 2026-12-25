import { PageHeader } from '../../components/PageHeader'

export function SystemHealthPage() {
  return (
    <div>
      <PageHeader title="System Health" description="Status of Laravel Core, Payment Orchestrator, Webhook Engine, and Risk Engine." />
      <div className="rounded-xl border border-dashed border-slate-800 bg-slate-900 p-8 text-sm text-slate-400">
        System Health module scaffolded.
      </div>
    </div>
  )
}
