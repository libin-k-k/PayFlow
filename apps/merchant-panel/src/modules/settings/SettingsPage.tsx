import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/PageHeader'
import { StatusBadge } from '../../components/StatusBadge'
import { fetchMerchantProfile, updateMerchantProfile } from '../../services/api'
import type { MerchantProfile } from '../../types'

export function SettingsPage() {
  const [profile, setProfile] = useState<MerchantProfile | null>(null)
  const [businessName, setBusinessName] = useState('')
  const [email, setEmail] = useState('')
  const [isLoading, setIsLoading] = useState(true)
  const [isSaving, setIsSaving] = useState(false)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)
  const [validationError, setValidationError] = useState<string | null>(null)
  const [successMessage, setSuccessMessage] = useState<string | null>(null)

  const loadProfile = useCallback(async () => {
    setIsLoading(true)
    setErrorMessage(null)
    try {
      const data = await fetchMerchantProfile()
      setProfile(data)
      setBusinessName(data.business_name)
      setEmail(data.email ?? '')
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Failed to load merchant profile.')
    } finally {
      setIsLoading(false)
    }
  }, [])

  useEffect(() => {
    void loadProfile()
  }, [loadProfile])

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const trimmedBusiness = businessName.trim()
    const trimmedEmail = email.trim()

    if (trimmedBusiness.length < 2) {
      setValidationError('Business name must be at least 2 characters.')
      return
    }
    if (!trimmedEmail.includes('@')) {
      setValidationError('Enter a valid contact email address.')
      return
    }

    setValidationError(null)
    setErrorMessage(null)
    setSuccessMessage(null)
    setIsSaving(true)

    try {
      const updated = await updateMerchantProfile({
        business_name: trimmedBusiness,
        email: trimmedEmail,
      })
      setProfile(updated)
      setBusinessName(updated.business_name)
      setEmail(updated.email ?? '')
      setSuccessMessage('Merchant profile updated.')
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Unable to update merchant profile.')
    } finally {
      setIsSaving(false)
    }
  }

  return (
    <div>
      <PageHeader
        title="Settings"
        description="View merchant account details and update business contact information."
      />

      {errorMessage && (
        <div className="pf-alert pf-alert--error" role="alert">
          {errorMessage}
        </div>
      )}

      {successMessage && (
        <div className="pf-alert pf-alert--success" role="status">
          {successMessage}
        </div>
      )}

      {isLoading ? (
        <div className="pf-card">
          <div className="pf-skeleton" />
        </div>
      ) : profile ? (
        <div className="grid gap-6 lg:grid-cols-2">
          <div className="pf-card">
            <h2 className="pf-section-title">Account Summary</h2>
            <dl className="mt-4 space-y-3 text-sm">
              <div className="flex items-center justify-between">
                <dt className="pf-muted">Merchant Code</dt>
                <dd className="pf-mono">{profile.code}</dd>
              </div>
              <div className="flex items-center justify-between">
                <dt className="pf-muted">Legal Name</dt>
                <dd>{profile.legal_name ?? profile.business_name}</dd>
              </div>
              <div className="flex items-center justify-between">
                <dt className="pf-muted">Account Status</dt>
                <dd>
                  <StatusBadge status={profile.status} />
                </dd>
              </div>
              <div className="flex items-center justify-between">
                <dt className="pf-muted">KYC Status</dt>
                <dd>
                  <StatusBadge status={profile.kyc_status} />
                </dd>
              </div>
              <div className="flex items-center justify-between">
                <dt className="pf-muted">Settlement Currency</dt>
                <dd className="pf-mono">{profile.currency}</dd>
              </div>
              <div className="flex items-center justify-between">
                <dt className="pf-muted">Settlement Cycle</dt>
                <dd className="pf-mono">{profile.settlement_cycle}</dd>
              </div>
            </dl>
          </div>

          <div className="pf-card">
            <h2 className="pf-section-title">Business Profile</h2>
            <form className="mt-4" onSubmit={handleSubmit} noValidate>
              {validationError && (
                <div className="pf-alert pf-alert--error" role="alert">
                  {validationError}
                </div>
              )}

              <div className="pf-field">
                <label htmlFor="merchant-business-name" className="pf-label">
                  Business Name
                </label>
                <input
                  id="merchant-business-name"
                  type="text"
                  className="pf-input"
                  value={businessName}
                  onChange={(e) => setBusinessName(e.target.value)}
                  maxLength={160}
                  disabled={isSaving}
                  required
                />
              </div>

              <div className="pf-field">
                <label htmlFor="merchant-email" className="pf-label">
                  Contact Email
                </label>
                <input
                  id="merchant-email"
                  type="email"
                  className="pf-input"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  maxLength={160}
                  disabled={isSaving}
                  required
                />
              </div>

              <button
                type="submit"
                className="pf-btn pf-btn--primary"
                disabled={isSaving}
              >
                {isSaving ? 'Saving...' : 'Save Changes'}
              </button>
            </form>
          </div>
        </div>
      ) : null}
    </div>
  )
}
