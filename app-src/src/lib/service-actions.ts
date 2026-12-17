import { ApiError, action, type ActionOptions, type ActionParams } from './api'
import { persistentIdempotencyKey } from './idempotency'
import type {
  AutoRenewPreview,
  AutoRenewSetResult,
  AutoRenewSpec,
  AutoRenewState,
  ChangeLinkResult,
  DeleteExpiredResult,
  EditNoteResult,
  ExtraOptions,
  ExtraPurchaseResult,
  RenewResult,
  ReportIssueResult,
  ServiceToggleResult,
  TestAccountResult,
} from './types'

/**
 * Service-management requests. Every value coming from a route, the panel or
 * a form is coerced to a bounded scalar before it is sent - the PHP handlers
 * read scalars only (`mini_scalar_str`, explicit casts), so arrays/objects or
 * oversized strings must never reach them.
 */

const MAX_USERNAME = 64
const MAX_NOTE = 300
const MAX_REPORT = 2000

export function guardUsername(value: unknown): string {
  if (typeof value !== 'string') return ''
  return value.trim().slice(0, MAX_USERNAME)
}

export function guardNote(value: unknown): string {
  if (typeof value !== 'string') return ''
  return value.trim().slice(0, MAX_NOTE)
}

export function guardReportText(value: unknown): string {
  if (typeof value !== 'string') return ''
  return value.trim().slice(0, MAX_REPORT)
}

function requireUsername(username: unknown): string {
  const clean = guardUsername(username)
  if (!clean) throw new ApiError('Invalid service username.', 0, 'invalid')
  return clean
}

function requireInvoiceId(idInvoice: unknown): string {
  // id_invoice is a scalar-string token column (32-char hex), not a number:
  // the string path returns the trimmed token verbatim, bounded to the
  // column width; only a legacy numeric caller passes a safe integer.
  if (typeof idInvoice === 'string') {
    const clean = idInvoice.trim()
    if (!clean || clean.length > 200) {
      throw new ApiError('Invalid invoice id.', 0, 'invalid')
    }
    return clean
  }
  if (typeof idInvoice === 'number' && Number.isSafeInteger(idInvoice) && idInvoice > 0) {
    return String(idInvoice)
  }
  throw new ApiError('Invalid invoice id.', 0, 'invalid')
}

export async function toggleService(
  username: unknown,
  active: boolean,
): Promise<ServiceToggleResult> {
  const clean = requireUsername(username)
  const response = await action<ServiceToggleResult>(
    'service_toggle',
    { username: clean, active: active ? 'true' : 'false' },
    { method: 'POST' },
  )
  return response.obj
}

export async function editServiceNote(
  username: unknown,
  note: unknown,
): Promise<EditNoteResult> {
  const clean = requireUsername(username)
  const response = await action<EditNoteResult>(
    'edit_note',
    { username: clean, note: guardNote(note) },
    { method: 'POST' },
  )
  return response.obj
}

export async function rotateSubscriptionLink(username: unknown): Promise<ChangeLinkResult> {
  const clean = requireUsername(username)
  const response = await action<ChangeLinkResult>(
    'change_link',
    { username: clean },
    { method: 'POST' },
  )
  return response.obj
}

export async function deleteExpiredService(username: unknown): Promise<DeleteExpiredResult> {
  const clean = requireUsername(username)
  const response = await action<DeleteExpiredResult>(
    'delete_expired',
    { username: clean },
    { method: 'POST' },
  )
  return response.obj
}

/**
 * Permanently deletes an owned service behind the delete_service flag. The
 * key is optional (R7): a caller retrying the same attempt passes its stored
 * key, otherwise the persistent helper reuses one key per username:id_invoice
 * intent. The server stores only a success, so reusing the key after a
 * 502/409/422 failure is safe; a different row is a different intent.
 */
export async function deleteService(
  username: unknown,
  idInvoice: unknown,
  idempotencyKey?: string,
): Promise<DeleteExpiredResult> {
  const clean = requireUsername(username)
  const invoiceId = requireInvoiceId(idInvoice)
  const key =
    typeof idempotencyKey === 'string' && idempotencyKey.trim()
      ? idempotencyKey.trim()
      : persistentIdempotencyKey('service-delete', `${clean}:${invoiceId}`)
  const response = await action<DeleteExpiredResult>(
    'delete_service',
    { username: clean, id_invoice: invoiceId, idempotency_key: key },
    { method: 'POST' },
  )
  return response.obj
}

/**
 * Maps a setup-sheet spec to the auto_extend_* request fields. `months` is a
 * filter only: the backend resolves the product and stores the product spec.
 */
export function autoRenewSpecParams(spec: AutoRenewSpec): ActionParams {
  if (spec.mode === 'volume_days') {
    return { mode: 'volume_days', volume_gb: spec.volumeGb ?? 0, days: spec.days ?? 0 }
  }
  if (spec.mode === 'months') {
    return { mode: 'months', months: spec.months ?? 0, product_id: spec.productId ?? '' }
  }
  return { mode: 'product', product_id: spec.productId ?? '' }
}

/** Read-only price/sufficiency preview for a spec; writes nothing. */
export async function previewAutoRenew(
  username: unknown,
  idInvoice: unknown,
  spec: AutoRenewSpec,
): Promise<AutoRenewPreview> {
  const clean = requireUsername(username)
  const invoiceId = requireInvoiceId(idInvoice)
  const response = await action<AutoRenewPreview>('auto_extend_preview', {
    username: clean,
    id_invoice: invoiceId,
    ...autoRenewSpecParams(spec),
  })
  return response.obj
}

/**
 * Intent string of one auto-renew set attempt. Key creation and the
 * post-success clear must derive it the same way, or a delivered key is never
 * forgotten and the next identical intent replays instead of writing.
 */
export function autoRenewSetIntent(
  username: string,
  idInvoice: string,
  spec: AutoRenewSpec,
  renewAtAnyPrice: boolean,
  retries: 0 | 1 | 2,
): string {
  return `${username}:${idInvoice}:${JSON.stringify(spec)}:${renewAtAnyPrice ? 1 : 0}:${retries}`
}

/** Intent string of one auto-renew off attempt (see autoRenewSetIntent). */
export function autoRenewOffIntent(username: string, idInvoice: string): string {
  return `${username}:${idInvoice}`
}

/**
 * Enables auto-renew for an owned service. The key is optional (R7) like
 * deleteService: a caller retrying the same attempt passes its stored key,
 * otherwise the persistent helper reuses one key per payload intent.
 */
export async function setAutoRenew(
  username: unknown,
  idInvoice: unknown,
  spec: AutoRenewSpec,
  renewAtAnyPrice: boolean,
  retries: 0 | 1 | 2,
  idempotencyKey?: string,
): Promise<AutoRenewSetResult> {
  const clean = requireUsername(username)
  const invoiceId = requireInvoiceId(idInvoice)
  const key =
    typeof idempotencyKey === 'string' && idempotencyKey.trim()
      ? idempotencyKey.trim()
      : persistentIdempotencyKey('auto-renew-set', autoRenewSetIntent(clean, invoiceId, spec, renewAtAnyPrice, retries))
  const response = await action<AutoRenewSetResult>(
    'auto_extend_set',
    {
      username: clean,
      id_invoice: invoiceId,
      ...autoRenewSpecParams(spec),
      renew_at_any_price: renewAtAnyPrice,
      retries,
      idempotency_key: key,
    },
    { method: 'POST' },
  )
  return response.obj
}

/**
 * Stops auto-renew. Works even when the feature flag is off (the server has no
 * flag/status/panel gate here), so the key follows the same optional R7
 * pattern as setAutoRenew.
 */
export async function disableAutoRenew(
  username: unknown,
  idInvoice: unknown,
  idempotencyKey?: string,
): Promise<{ auto_renew: AutoRenewState }> {
  const clean = requireUsername(username)
  const invoiceId = requireInvoiceId(idInvoice)
  const key =
    typeof idempotencyKey === 'string' && idempotencyKey.trim()
      ? idempotencyKey.trim()
      : persistentIdempotencyKey('auto-renew-off', autoRenewOffIntent(clean, invoiceId))
  const response = await action<{ auto_renew: AutoRenewState }>(
    'auto_extend_off',
    { username: clean, id_invoice: invoiceId, idempotency_key: key },
    { method: 'POST' },
  )
  return response.obj
}

export async function reportServiceIssue(
  username: unknown,
  text: unknown,
): Promise<ReportIssueResult> {
  const clean = requireUsername(username)
  const message = guardReportText(text)
  if (!message) throw new ApiError('Report text is required.', 0, 'invalid')
  const response = await action<ReportIssueResult>(
    'report_issue',
    { username: clean, text: message },
    { method: 'POST' },
  )
  return response.obj
}

/** Free trial account; the only service action with server idempotency. */
export async function createTestAccount(idempotencyKey: string): Promise<TestAccountResult> {
  const options: ActionOptions = { method: 'POST', idempotencyKey }
  const response = await action<TestAccountResult>('usertest', {}, options)
  return response.obj
}

export interface RenewInput {
  username: string
  /** Product code from the service's panel; omit when renewing custom volume. */
  productId?: string
  customService?: { trafficGb: number; timeDays: number }
}

/**
 * Extends an existing service. The server resolves the panel from the service
 * itself, re-prices the renewal (including the account discount) and debits the
 * wallet atomically; a retry with the same idempotency key replays the result.
 */
export async function renewService(
  input: RenewInput,
  idempotencyKey: string,
): Promise<RenewResult> {
  const clean = requireUsername(input.username)
  const params: ActionParams = { username: clean }
  if (input.productId) params.product_id = input.productId
  if (input.customService) {
    // The renew handler names these volume_gb/time_days (purchase uses
    // traffic_gb/time_days), so they are mapped explicitly.
    params.custom_service = {
      volume_gb: input.customService.trafficGb,
      time_days: input.customService.timeDays,
    }
  }
  if (!input.productId && !input.customService) {
    throw new ApiError('A plan or custom volume is required.', 0, 'invalid')
  }
  const response = await action<RenewResult>('renew', params, {
    method: 'POST',
    idempotencyKey,
  })
  return response.obj
}

export type ExtraType = 'volume' | 'time'

/** Which add-ons the service's panel offers, with role prices and limits. */
export async function getExtraOptions(username: unknown): Promise<ExtraOptions> {
  const clean = requireUsername(username)
  const response = await action<ExtraOptions>('extra_options', { username: clean })
  return response.obj
}

/**
 * Buys extra volume or time for an owned service. The server re-prices the
 * order, debits the wallet atomically and refunds it if the panel fails; a
 * retry with the same idempotency key replays the stored success.
 */
export async function purchaseExtra(
  input: { username: string; type: ExtraType; amount: number },
  idempotencyKey: string,
): Promise<ExtraPurchaseResult> {
  const clean = requireUsername(input.username)
  const amount = Math.floor(input.amount)
  if (!Number.isFinite(amount) || amount < 1) {
    throw new ApiError('Invalid amount.', 0, 'invalid')
  }
  const response = await action<ExtraPurchaseResult>(
    'extra_purchase',
    { username: clean, type: input.type, amount },
    { method: 'POST', idempotencyKey },
  )
  return response.obj
}
