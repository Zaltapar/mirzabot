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
  return true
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
