import { PageHeader } from '../../components/PageHeader'

export function PaymentsPage() {
  return (
    <div>
      <PageHeader
        title="Payments"
        description="Inspect authorized, captured, and failed payment transactions."
      />
      <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-sm text-slate-500">
        Payments module ready for integration with Laravel Core and Payment Orchestrator.
      </div>
    </div>
  )
}
