import type { TranslationKey } from './i18n'

export function statusLabelKey(status: string): TranslationKey {
  const normalized = status.trim().toLowerCase()
  switch (normalized) {
    case 'active':
      return 'status.active'
    case 'disabled':
      return 'status.disabled'
    case 'expired':
    case 'end_of_time':
    case 'end_of_volume':
      return 'status.expired'
    case 'limited':
      return 'status.limited'
    case 'on_hold':
    case 'send_on_hold':
    case 'sendedwarn':
      return 'status.onHold'
    default:
      return 'status.unknown'
  }
}

export type BadgeVariant = 'default' | 'success' | 'warning' | 'destructive' | 'muted'

export function statusBadgeVariant(status: string): BadgeVariant {
  const normalized = status.trim().toLowerCase()
  if (normalized === 'active') return 'success'
  if (normalized === 'disabled') return 'muted'
  if (normalized === 'expired' || normalized === 'end_of_time' || normalized === 'end_of_volume') {
    return 'destructive'
  }
  if (normalized === 'limited' || normalized === 'on_hold' || normalized === 'send_on_hold') {
    return 'warning'
  }
  return 'default'
}
