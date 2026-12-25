import { PageHeader } from '../../components/PageHeader'

export function SettlementsPage() {
  return (
    <div className="pf-page">
      <PageHeader title="Settlements" description="Approve payout batches and monitor settlement clearing." />
      <div className="pf-card pf-card--empty">
        Settlement operations workspace is ready. Payout batches and clearing status will appear here.
      </div>
    </div>
  )
}
