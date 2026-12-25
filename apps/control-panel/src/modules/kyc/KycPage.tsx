import { PageHeader } from '../../components/PageHeader'

export function KycPage() {
  return (
    <div className="pf-page">
      <PageHeader title="KYC / KYB" description="Verify merchant identity documents and compliance checks." />
      <div className="pf-card pf-card--empty">
        KYC review workspace is ready. Pending verification cases will appear here.
      </div>
    </div>
  )
}
