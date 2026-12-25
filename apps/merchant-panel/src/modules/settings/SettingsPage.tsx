import { PageHeader } from '../../components/PageHeader'

export function SettingsPage() {
  return (
    <div>
      <PageHeader
        title="Settings"
        description="Manage merchant profile, team roles, and payout preferences."
      />
      <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-sm text-slate-500">
        Settings module scaffolded.
      </div>
    </div>
  )
}
