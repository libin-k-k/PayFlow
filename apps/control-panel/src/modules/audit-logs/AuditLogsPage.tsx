import { PageHeader } from '../../components/PageHeader'

export function AuditLogsPage() {
  return (
    <div className="pf-page">
      <PageHeader title="Audit Logs" description="Immutable log of operator actions and configuration changes." />
      <div className="pf-card pf-card--empty">
        Audit workspace is ready. Operator actions and configuration changes will appear here.
      </div>
    </div>
  )
}
