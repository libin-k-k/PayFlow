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
    case 'SUCCEEDED':
    case 'WON':
    case 'MATCHED':
    case 'CREDIT':
      return 'success'
    case 'PENDING':
    case 'PROCESSING':
    case 'UNKNOWN':
    case 'CHECKING':
    case 'OPEN':
    case 'UNDER_REVIEW':
      return 'warning'
    case 'AUTHORIZED':
    case 'DEBIT':
      return 'info'
    case 'FAILED':
    case 'REVOKED':
    case 'CANCELLED':
    case 'EXPIRED':
    case 'OFFLINE':
    case 'LOST':
    case 'MISMATCHED':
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
