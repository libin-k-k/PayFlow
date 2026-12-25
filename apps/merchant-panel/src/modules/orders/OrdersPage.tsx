import { PageHeader } from '../../components/PageHeader'

export function OrdersPage() {
  return (
    <div>
      <PageHeader
        title="Orders"
        description="Track customer orders and linked payment intents."
      />
      <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-sm text-slate-500">
        Orders module scaffolded.
      </div>
    </div>
  )
}
