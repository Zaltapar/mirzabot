import { ApiError } from './api'
import type { TranslationKey } from './i18n'

type Translate = (key: TranslationKey) => string

/** Maps typed API failures to user-facing dictionary strings. */
export function apiErrorMessage(error: unknown, t: Translate): string {
  if (error instanceof ApiError) {
    switch (error.code) {
      case 'blocked':
        return t('errors.blocked')
      case 'rate_limited':
        return t('errors.rateLimited')
      case 'unauthorized':
        return t('errors.unauthorized')
      case 'no_init_data':
        return t('auth.openInTelegramDesc')
      case 'network':
        return t('errors.network')
      case 'server':
        return t('errors.server')
      default:
        return error.message || t('errors.unknown')
    }
  }
  return error instanceof Error ? error.message : t('errors.unknown')
}
