import { PageHeader } from '../../components/PageHeader'

export function WebhooksPage() {
  return (
    <div>
      <PageHeader title="Webhooks" description="Inspect webhook delivery queues, retries, and dead letters." />
      <div className="rounded-xl border border-dashed border-slate-800 bg-slate-900 p-8 text-sm text-slate-400">
        Webhooks module scaffolded.
      </div>
    </div>
  )
}
