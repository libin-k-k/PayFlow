import { PageHeader } from '../../components/PageHeader'

export function DevelopersPage() {
  return (
    <div>
      <PageHeader
        title="Developers"
        description="Configure API keys, webhook endpoints, and SDK integrations."
      />
      <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-sm text-slate-500">
        Developers module scaffolded.
      </div>
    </div>
  )
}
