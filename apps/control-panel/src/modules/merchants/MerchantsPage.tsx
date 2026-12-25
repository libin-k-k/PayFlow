import { PageHeader } from '../../components/PageHeader'

export function MerchantsPage() {
  return (
    <div className="pf-page">
      <PageHeader title="Merchants" description="Onboard, review, and manage merchant accounts." />
      <div className="pf-card pf-card--empty">
        Merchant operations workspace is ready. Account records will appear here once the control
        APIs are connected.
      </div>
    </div>
  )
}
