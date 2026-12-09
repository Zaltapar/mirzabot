import type { TranslationKey } from './i18n'
import type { BadgeVariant } from './status'

/**
 * Order history helpers.
 *
 * api/miniapp.php normalizes invoice and service_other statuses into one set
 * of groups (active, unpaid, expired, on_hold, removed, failed, unknown), so
 * the UI can translate them without knowing which table a row came from.
 */

export function orderStatusKey(status: string): TranslationKey {
  switch (status.trim().toLowerCase()) {
    case 'active':
      return 'history.statusActive'
    case 'unpaid':
      return 'history.statusUnpaid'
    case 'expired':
      return 'history.statusExpired'
    case 'on_hold':
      return 'history.statusOnHold'
    case 'removed':
      return 'history.statusRemoved'
    case 'failed':
      return 'history.statusFailed'
    case 'attachment':
      return 'history.statusAttachment'
    default:
      return 'history.statusUnknown'
  }
}

export function orderStatusVariant(status: string): BadgeVariant {
  switch (status.trim().toLowerCase()) {
    case 'active':
      return 'success'
    case 'unpaid':
    case 'on_hold':
      return 'warning'
    case 'expired':
    case 'failed':
      return 'destructive'
    case 'removed':
    case 'attachment':
      return 'muted'
    default:
      return 'default'
  }
}

/**
 * Display status of one history row. A `custom_service` row is a free
 * subscription-link attachment, not an active paid order, so it renders as a
 * muted attachment instead of "Active".
 */
export function orderDisplayStatus(item: { kind: string; product: string; status: string }): string {
  if (item.kind === 'service' && item.product.trim().toLowerCase() === 'custom_service') {
    return 'attachment'
  }
  return item.status
}

const SERVICE_TYPE_KEYS: Record<string, TranslationKey> = {
  extend_user: 'history.typeExtend',
  extend_user_by_admin: 'history.typeExtend',
  extends_not_user: 'history.typeExtend',
  extra_user: 'history.typeExtraVolume',
  extra_time_user: 'history.typeExtraTime',
  extra_not_user: 'history.typeExtraNotUser',
  custom_service: 'history.typeCustomService',
  change_location: 'history.typeChangeLocation',
  import_sub: 'history.typeImport',
  transfertouser: 'history.typeTransfer',
  referral_reward: 'history.typeReferral',
}

/** Localized label for a service_other type, or null to show the raw value. */
export function serviceTypeKey(type: string): TranslationKey | null {
  return SERVICE_TYPE_KEYS[type.trim()] ?? null
}
