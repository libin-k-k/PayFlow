import { PageHeader } from '../../components/PageHeader'

export function ReconciliationPage() {
  return (
    <div className="pf-page">
      <PageHeader title="Reconciliation" description="Match ledger entries against provider settlement reports." />
      <div className="pf-card pf-card--empty">
        Reconciliation workspace is ready. Statement mismatches and matched totals will appear here.
      </div>
    </div>
  )
}
