import { PageHeader } from '../../components/PageHeader'

export function RoutingPage() {
  return (
    <div className="pf-page">
      <PageHeader title="Routing" description="Configure smart routing rules, weights, and failover cascades." />
      <div className="pf-card pf-card--empty">
        Routing workspace is ready. Method-aware provider rules and failover order will appear here.
      </div>
    </div>
  )
}
