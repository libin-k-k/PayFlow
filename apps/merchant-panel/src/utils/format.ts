export function formatMinorAmount(amountMinor: number, currency = 'INR'): string {
  const major = amountMinor / 100
  const locale = currency === 'INR' ? 'en-IN' : 'en-US'

  return new Intl.NumberFormat(locale, {
    style: 'currency',
    currency,
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(major)
}

export function formatBasisPoints(bps: number): string {
  return `${(bps / 100).toFixed(2)}%`
}

export function formatDateTime(iso: string | null): string {
  if (!iso) {
    return '-'
  }
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) {
    return '-'
  }
  return new Intl.DateTimeFormat('en-IN', {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(date)
}
