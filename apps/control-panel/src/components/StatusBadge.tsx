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
    case 'ONLINE':
    case 'OK':
    case 'CLOSED':
    case 'APPROVE':
      return 'success'
    case 'PENDING':
    case 'PROCESSING':
    case 'UNKNOWN':
    case 'CHECKING':
    case 'HALF_OPEN':
    case 'MANUAL_REVIEW':
      return 'warning'
    case 'AUTHORIZED':
      return 'info'
    case 'FAILED':
    case 'REVOKED':
    case 'CANCELLED':
    case 'EXPIRED':
    case 'OFFLINE':
    case 'OPEN':
    case 'REJECT':
    case 'SUSPENDED':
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
