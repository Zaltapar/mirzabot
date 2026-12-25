import { ApiError } from './api'
import type { TranslationKey } from './i18n'

type Translate = (key: TranslationKey) => string

/** Maps typed API failures to user-facing dictionary strings. */
export function apiErrorMessage(error: unknown, t: Translate): string {
  if (error instanceof ApiError) {
    if (error.message === 'service_shared') return t('service.deleteShared')
    if (error.message === 'service_check_failed') return t('service.deleteCheckFailed')
    if (error.message === 'pending_request') return t('service.deletePending')
    if (error.message === 'panel_failed') return t('service.deletePanelFailed')
    // Exact panel message from mini_service when the marzban_panel row is gone.
    if (error.message === 'Panel Not Found') return t('service.panelUnavailable')
    if (error.message === 'Renewal is not available for imported subscriptions') return t('service.importedNoRenew')
    if (error.message === 'export_failed') return t('admin.exportFailed')
    if (error.message === 'keyboard_invalid') return t('admin.importKeyboardInvalid')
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
