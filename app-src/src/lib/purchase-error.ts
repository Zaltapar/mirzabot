import { ApiError } from './api'
import { apiErrorMessage } from './error-message'
import type { TFunction } from './i18n'

/**
 * Shared mapping for failures of the purchase/renew handlers, used by both the
 * wallet checkout and the card checkout so the same server error always reads
 * the same in the UI.
 */
export function purchaseErrorMessage(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    switch (error.message) {
      case 'terms_required':
        return t('checkout.termsRequired')
      case 'channel_required':
        return t('checkout.channelRequired')
      case 'feature_disabled':
        return t('checkout.featureDisabled')
    }
    // The renew handler reports a short wallet balance as HTTP 402.
    if (error.status === 402 || error.message === 'insufficient_balance') {
      return t('checkout.insufficientBalance')
    }
    // Business 403s (product unavailable, invalid volume) are not session
    // expiry; surface the server's localized message instead.
    if (
      error.code === 'unauthorized' &&
      error.message !== 'Token invalid' &&
      error.message !== 'Token expired'
    ) {
      return error.message
    }
    // Localized business errors (e.g. insufficient balance) arrive as 5xx.
    if (error.code === 'server' && error.message && !/^Request failed/.test(error.message)) {
      return error.message
    }
  }
  return apiErrorMessage(error, t)
}

/** Business errors that the account screen can resolve (terms / channel). */
export function purchaseErrorTarget(error: unknown): 'terms' | 'channel' | null {
  if (!(error instanceof ApiError)) return null
  if (error.message === 'terms_required') return 'terms'
  if (error.message === 'channel_required') return 'channel'
  return null
}
