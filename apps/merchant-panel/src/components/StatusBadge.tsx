interface StatusBadgeProps {
  status: string
}

function resolveTone(status: string): 'success' | 'warning' | 'danger' | 'info' | 'neutral' {
  switch (status.toUpperCase()) {
    case 'CAPTURED':
    case 'PAID':
    case 'SETTLED':
    case 'ACTIVE':
    case 'VERIFIED':
      return 'success'
    case 'PENDING':
    case 'PROCESSING':
    case 'UNKNOWN':
      return 'warning'
    case 'AUTHORIZED':
      return 'info'
    case 'FAILED':
    case 'REVOKED':
    case 'CANCELLED':
    case 'EXPIRED':
      return 'danger'
    default:
      return 'neutral'
  }
}

export function StatusBadge({ status }: StatusBadgeProps) {
  const tone = resolveTone(status)
  return (
    <span className={`pf-badge pf-badge--${tone}`} aria-label={`Status: ${status}`}>
      <span className="pf-badge-dot" aria-hidden="true" />
      <span>{status}</span>
    </span>
  )
}
