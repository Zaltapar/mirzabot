import type { TranslationKey } from './i18n'
import type { BadgeVariant } from './status'
import type { PaymentHistoryItem } from './types'

/**
 * Payment_report status mapping. The bot writes paid / Unpaid / waiting /
 * expire / reject / rejected, and a refunded payment keeps its status but gets
 * `refunded_at`. Anything unknown is shown defensively as "unknown".
 */

function status(item: PaymentHistoryItem): string {
  return String(item.payment_Status ?? '').trim().toLowerCase()
}

export function isPaymentRefunded(item: PaymentHistoryItem): boolean {
  return Boolean(String(item.refunded_at ?? '').trim())
}

/** Unpaid/waiting rows older than this are treated as abandoned. */
export const PENDING_PAYMENT_MAX_AGE_MS = 24 * 60 * 60 * 1000

function pad(value: number): string {
  return String(value).padStart(2, '0')
}

/**
 * Parses the API's Gregorian "Y/m/d H:i:s" time. It is Tehran wall-clock time,
 * so it is anchored to +03:30; the exact zone barely matters for an age check.
 */
function paymentTime(item: PaymentHistoryItem): number | null {
  const text = String(item.time ?? '').trim()
  const match = text.match(/^(\d{4})\/(\d{1,2})\/(\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?/)
  if (!match) return null
  const time = Date.parse(
    `${match[1]}-${pad(Number(match[2]))}-${pad(Number(match[3]))}T` +
      `${pad(Number(match[4] ?? 0))}:${match[5] ?? '00'}:${match[6] ?? '00'}+03:30`,
  )
  return Number.isFinite(time) ? time : null
}

/** True when an unresolved payment is old enough to be considered abandoned. */
export function isPaymentStale(item: PaymentHistoryItem, now = Date.now()): boolean {
  const time = paymentTime(item)
  return time !== null && now - time > PENDING_PAYMENT_MAX_AGE_MS
}

export function isPaymentPaid(item: PaymentHistoryItem): boolean {
  return status(item) === 'paid' && !isPaymentRefunded(item)
}

/** A payment the bot may still resolve (gateway return, receipt review). */
export function isPaymentPending(item: PaymentHistoryItem): boolean {
  if (isPaymentRefunded(item)) return false
  const value = status(item)
  if (value === 'paid' || value === 'expire' || value === 'reject' || value === 'rejected') {
    return false
  }
  // The bot's expiry job may not have touched an abandoned order yet.
  return !isPaymentStale(item)
}

export function paymentStatusKey(item: PaymentHistoryItem): TranslationKey {
  if (isPaymentRefunded(item)) return 'wallet.statusRefunded'
  switch (status(item)) {
    case 'paid':
      return 'wallet.statusPaid'
    case 'unpaid':
      return 'wallet.statusUnpaid'
    case 'waiting':
      return 'wallet.statusWaiting'
    case 'expire':
      return 'wallet.statusExpired'
    case 'reject':
    case 'rejected':
      return 'wallet.statusRejected'
    default:
      return 'wallet.statusUnknown'
  }
}

export function paymentStatusVariant(item: PaymentHistoryItem): BadgeVariant {
  if (isPaymentRefunded(item)) return 'muted'
  switch (status(item)) {
    case 'paid':
      return 'success'
    case 'unpaid':
    case 'waiting':
      return 'warning'
    case 'expire':
      return 'muted'
    case 'reject':
    case 'rejected':
      return 'destructive'
    default:
      return 'default'
  }
}

const METHOD_KEYS: Record<string, TranslationKey> = {
  'cart to cart': 'topup.methodCard',
  'card to card': 'topup.methodCard',
  cart_to_offline: 'topup.methodCard',
  zarinpal: 'topup.methodZarinpal',
  aqayepardakht: 'topup.methodAqayepardakht',
  variza: 'topup.methodVariza',
}

/** Known gateway labels get dictionary text; unknown methods show the raw API value. */
export function paymentMethodKey(method: string | null | undefined): TranslationKey | null {
  const value = String(method ?? '').trim().toLowerCase()
  return METHOD_KEYS[value] ?? null
}
