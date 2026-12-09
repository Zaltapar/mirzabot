import { action, type ActionParams } from './api'
import type {
  CardOrderStatus,
  CardPurchaseResult,
  PurchaseResult,
  TopUpMethod,
  WalletTopUpResult,
} from './types'

/**
 * Request helpers for the buying flow. The server is always authoritative
 * about prices, balance and payment state; these only shape the payloads.
 */

export interface PurchaseInput {
  countryId: string
  /** Product code from the `services` list; omitted for custom-volume buys. */
  serviceId?: string
  customService?: { trafficGb: number; timeDays: number }
  customUsername?: string
  customNote?: string
}

/** Shared purchase payload: wallet and card modes validate the same fields. */
function purchaseParams(input: PurchaseInput): ActionParams {
  const params: ActionParams = { country_id: input.countryId }
  if (input.serviceId) params.service_id = input.serviceId
  if (input.customService) {
    params.custom_service = {
      traffic_gb: input.customService.trafficGb,
      time_days: input.customService.timeDays,
    }
  }
  if (input.customUsername) params.custom_username = input.customUsername
  if (input.customNote) params.custom_note = input.customNote
  return params
}

export async function purchasePlan(
  input: PurchaseInput,
  idempotencyKey: string,
): Promise<PurchaseResult> {
  const response = await action<PurchaseResult>('purchase', purchaseParams(input), {
    method: 'POST',
    idempotencyKey,
  })
  return response.obj
}

/**
 * Card checkout answer. A positive price returns the card details to pay; a
 * zero-price order keeps the server's wallet path and answers with the normal
 * wallet success (service delivered, no card), so callers must handle both.
 */
export type CardPurchaseOutcome =
  | { kind: 'card'; card: CardPurchaseResult }
  | { kind: 'wallet'; purchase: PurchaseResult }

/**
 * Same purchase validation, but the full price is paid card-to-card: the
 * wallet is untouched and the service is delivered after admin confirmation.
 */
export async function purchasePlanByCard(
  input: PurchaseInput,
  idempotencyKey: string,
  signal?: AbortSignal,
): Promise<CardPurchaseOutcome> {
  const params = purchaseParams(input)
  params.pay_method = 'card'
  const response = await action<CardPurchaseResult & Partial<PurchaseResult>>('purchase', params, {
    method: 'POST',
    idempotencyKey,
    signal,
  })
  const obj = response.obj
  // The server never creates a card invoice for a free order: it delivers it
  // through the wallet path and omits the card fields. `success` covers a
  // deferred provisioning answer that has no service object yet.
  if (obj && typeof obj === 'object' && !obj.card_number && (obj.service || obj.success === true)) {
    return { kind: 'wallet', purchase: obj as PurchaseResult }
  }
  return { kind: 'card', card: obj as CardPurchaseResult }
}

/** Polls one card order; only the caller's own payment id resolves. */
export async function fetchOrderStatus(orderId: string): Promise<CardOrderStatus> {
  const response = await action<CardOrderStatus>('order_status', { order_id: orderId })
  return response.obj
}

export async function topUpWallet(
  amount: number,
  method: TopUpMethod,
  idempotencyKey: string,
): Promise<WalletTopUpResult> {
  const response = await action<WalletTopUpResult>(
    'wallet_topup',
    { amount, method },
    { method: 'POST', idempotencyKey },
  )
  return response.obj
}

/**
 * The miniapp API does not expose the configured deposit minimum; this is the
 * server default from deposit_limits_get() and is only used to prefill the
 * top-up form. The server stays authoritative and rejects out-of-range amounts.
 */
export const DEFAULT_MIN_TOPUP = 20_000

/**
 * UUID for the Idempotency-Key header. randomUUID needs a secure context, so
 * older WebViews fall back to random bytes, then to a timestamp.
 */
export function newIdempotencyKey(): string {
  try {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
      return crypto.randomUUID()
    }
    if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
      const bytes = crypto.getRandomValues(new Uint8Array(16))
      return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
    }
  } catch {
    // Fall through to the timestamp-based key.
  }
  return `k-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`
}
