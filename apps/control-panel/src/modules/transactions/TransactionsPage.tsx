import { PageHeader } from '../../components/PageHeader'

export function TransactionsPage() {
  return (
    <div className="pf-page">
      <PageHeader title="Transactions" description="Monitor live platform transactions across all merchants." />
      <div className="pf-card pf-card--empty">
        Transaction monitoring workspace is ready. Platform-wide payment activity will appear here.
      </div>
    </div>
  )
}
