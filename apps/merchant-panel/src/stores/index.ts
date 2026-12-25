export interface MerchantSessionState {
  merchantId: string | null
  environment: 'sandbox' | 'live'
}

export const initialMerchantSessionState: MerchantSessionState = {
  merchantId: null,
  environment: 'sandbox',
}
