import { ApiError, action } from './api'
import { newIdempotencyKey } from './buying'
import type { AdminRemoveRequestDecideResult } from './types'

/**
 * Administrator mutations for the admin section. Every value coming from a
 * route, a DTO row or a form is coerced to a bounded scalar before it is
 * sent - the PHP handlers read scalars only, so arrays/objects or oversized
 * strings must never reach them. Invalid ids and amounts throw ApiError
 * pre-request, mirroring service-actions.ts.
 *
 * Idempotency: every mutation sends a fresh idempotency_key generated here
 * (one per call). A caller retrying the same attempt may pass its stored key
 * as the trailing argument instead; the server scopes claims by actor,
 * action and key only (never the payload), so a stored key must only be
 * reused for the exact same payload. The mutation layer in the admin
 * screens owns per-attempt key reuse.
 *
 * id_invoice and receipt_id are scalar-string tokens (hex), passed through
 * verbatim as strings - never numeric-cast.
 */

const MAX_REASON = 255
const MAX_TEXT = 4096
const MAX_TOKEN = 200
const MAX_PANEL_NAME = 200

function fail(message: string): never {
  throw new ApiError(message, 0, 'invalid')
}

function resolveIdempotencyKey(idempotencyKey?: string): string {
  return typeof idempotencyKey === 'string' && idempotencyKey.trim()
    ? idempotencyKey.trim()
    : newIdempotencyKey()
}

/** Trimmed, length-bounded string; '' for any non-string input. */
function guardText(value: unknown, max: number): string {
  if (typeof value !== 'string') return ''
  return value.trim().slice(0, max)
}

/** Positive safe-integer user id from a number or a decimal string. */
function requireTargetUserId(value: unknown): number {
  if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
    return value
  }
  if (typeof value === 'string') {
    const clean = value.trim()
    if (/^\d+$/.test(clean)) {
      const parsed = Number(clean)
      if (Number.isSafeInteger(parsed) && parsed > 0) return parsed
    }
  }
  return fail('Invalid target user id.')
}

/**
 * Scalar-string token (id_invoice / receipt_id): the string form is returned
 * verbatim (trimmed, bounded); only a legacy numeric caller passes through a
 * safe positive integer.
 */
function requireTokenId(value: unknown, label: string): string {
  if (typeof value === 'string') {
    const clean = value.trim()
    if (clean && clean.length <= MAX_TOKEN) return clean
    fail(label)
  }
  if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
    return String(value)
  }
  return fail(label)
}

function requirePositiveInt(value: unknown, label: string): number {
  if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
    return value
  }
  if (typeof value === 'string') {
    const clean = value.trim()
    if (/^\d+$/.test(clean)) {
      const parsed = Number(clean)
      if (Number.isSafeInteger(parsed) && parsed > 0) return parsed
    }
  }
  return fail(label)
}

function requireNonNegativeInt(value: unknown, label: string): number {
  if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0) {
    return value
  }
  if (typeof value === 'string') {
    const clean = value.trim()
    if (/^\d+$/.test(clean)) {
      const parsed = Number(clean)
      if (Number.isSafeInteger(parsed) && parsed >= 0) return parsed
    }
  }
  return fail(label)
}

/** Required reason text, trimmed and bounded to the server column width. */
function requireReason(value: unknown): string {
  const clean = guardText(value, MAX_REASON)
  if (!clean) fail('A reason is required.')
  return clean
}

function requirePanelName(value: unknown): string {
  const clean = guardText(value, MAX_PANEL_NAME)
  if (!clean) fail('Invalid panel name.')
  return clean
}

export interface AdminBalanceAdjustResult {
  balance: number
}

export type AdminBalanceDirection = 'add' | 'deduct' | 'zero'

export async function adminUserBalanceAdjust(
  targetUserId: unknown,
  direction: unknown,
  amount?: unknown,
  reason?: unknown,
  idempotencyKey?: string,
): Promise<AdminBalanceAdjustResult> {
  const targetId = requireTargetUserId(targetUserId)
  if (direction !== 'add' && direction !== 'deduct' && direction !== 'zero') {
    fail('Invalid balance direction.')
  }
  const cleanDirection = direction as AdminBalanceDirection
  const amountOmitted =
    amount === undefined ||
    amount === null ||
    (typeof amount === 'string' && amount.trim() === '')
  const cleanAmount =
    cleanDirection === 'zero'
      ? amountOmitted
        ? 0
        : requireNonNegativeInt(amount, 'Invalid amount.')
      : requirePositiveInt(amount, 'Invalid amount.')
  const cleanReason = guardText(reason, MAX_REASON)
  const response = await action<AdminBalanceAdjustResult>(
    'admin_user_balance_adjust',
    {
      target_user_id: targetId,
      direction: cleanDirection,
      amount: cleanAmount,
      ...(cleanReason ? { reason: cleanReason } : {}),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminBalanceManualCreditResult {
  balance: number
  ref: string
}

export async function adminBalanceManualCredit(
  targetUserId: unknown,
  amount: unknown,
  reason: unknown,
  idempotencyKey?: string,
): Promise<AdminBalanceManualCreditResult> {
  const targetId = requireTargetUserId(targetUserId)
  const cleanAmount = requirePositiveInt(amount, 'Invalid amount.')
  const cleanReason = requireReason(reason)
  const response = await action<AdminBalanceManualCreditResult>(
    'admin_balance_manual_credit',
    {
      target_user_id: targetId,
      amount: cleanAmount,
      reason: cleanReason,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserBlockResult {
  user_status: string
}

export async function adminUserBlock(
  targetUserId: unknown,
  block: boolean,
  idempotencyKey?: string,
): Promise<AdminUserBlockResult> {
  const targetId = requireTargetUserId(targetUserId)
  const response = await action<AdminUserBlockResult>(
    'admin_user_block',
    {
      target_user_id: targetId,
      block,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserVerifyResult {
  number: string
}

export async function adminUserVerify(
  targetUserId: unknown,
  verified: boolean,
  idempotencyKey?: string,
): Promise<AdminUserVerifyResult> {
  const targetId = requireTargetUserId(targetUserId)
  const response = await action<AdminUserVerifyResult>(
    'admin_user_verify',
    {
      target_user_id: targetId,
      verified,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserConfirmPhoneResult {
  number: string
}

export async function adminUserConfirmPhone(
  targetUserId: unknown,
  idempotencyKey?: string,
): Promise<AdminUserConfirmPhoneResult> {
  const targetId = requireTargetUserId(targetUserId)
  const response = await action<AdminUserConfirmPhoneResult>(
    'admin_user_confirm_phone',
    {
      target_user_id: targetId,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserAffiliatesRemoveResult {
  affiliatescount: number
}

export async function adminUserAffiliatesRemove(
  targetUserId: unknown,
  idempotencyKey?: string,
): Promise<AdminUserAffiliatesRemoveResult> {
  const targetId = requireTargetUserId(targetUserId)
  const response = await action<AdminUserAffiliatesRemoveResult>(
    'admin_user_affiliates_remove',
    {
      target_user_id: targetId,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserLocationLimitResult {
  limit: number
}

export async function adminUserLocationLimit(
  targetUserId: unknown,
  limit: unknown,
  idempotencyKey?: string,
): Promise<AdminUserLocationLimitResult> {
  const targetId = requireTargetUserId(targetUserId)
  const cleanLimit = requireNonNegativeInt(limit, 'Invalid location limit.')
  const response = await action<AdminUserLocationLimitResult>(
    'admin_user_location_limit',
    {
      target_user_id: targetId,
      limit: cleanLimit,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserHidePanelResult {
  hidden: boolean
}

export async function adminUserHidePanel(
  targetUserId: unknown,
  hidden: boolean,
  panelName: unknown,
  idempotencyKey?: string,
): Promise<AdminUserHidePanelResult> {
  const targetId = requireTargetUserId(targetUserId)
  const cleanPanelName = requirePanelName(panelName)
  const response = await action<AdminUserHidePanelResult>(
    'admin_user_hide_panel',
    {
      target_user_id: targetId,
      hidden,
      panel_name: cleanPanelName,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserSendMessageResult {
  sent: boolean
}

export async function adminUserSendMessage(
  targetUserId: unknown,
  text: unknown,
  idempotencyKey?: string,
): Promise<AdminUserSendMessageResult> {
  const targetId = requireTargetUserId(targetUserId)
  if (typeof text !== 'string' || !text.trim()) fail('Message text is required.')
  if ([...text].length > MAX_TEXT) fail('Message text is too long.')
  const response = await action<AdminUserSendMessageResult>(
    'admin_user_send_message',
    {
      target_user_id: targetId,
      text,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminServiceExtendResult {
  id_invoice: string
  status: string
}

export async function adminServiceExtend(
  idInvoice: unknown,
  volumeGb: unknown,
  days: unknown,
  idempotencyKey?: string,
): Promise<AdminServiceExtendResult> {
  const invoiceId = requireTokenId(idInvoice, 'Invalid invoice id.')
  const cleanVolumeGb = requireNonNegativeInt(volumeGb, 'Invalid volume.')
  const cleanDays = requireNonNegativeInt(days, 'Invalid days.')
  if (cleanVolumeGb === 0 && cleanDays === 0) {
    fail('Volume or days must be greater than zero.')
  }
  const response = await action<AdminServiceExtendResult>(
    'admin_service_extend',
    {
      id_invoice: invoiceId,
      volume_gb: cleanVolumeGb,
      days: cleanDays,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminServiceDisableResult {
  status: string
}

export async function adminServiceDisable(
  idInvoice: unknown,
  disabled: boolean,
  idempotencyKey?: string,
): Promise<AdminServiceDisableResult> {
  const invoiceId = requireTokenId(idInvoice, 'Invalid invoice id.')
  const response = await action<AdminServiceDisableResult>(
    'admin_service_disable',
    {
      id_invoice: invoiceId,
      disabled,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminServiceRemoveResult {
  status: string
}

export async function adminServiceRemove(
  idInvoice: unknown,
  idempotencyKey?: string,
): Promise<AdminServiceRemoveResult> {
  const invoiceId = requireTokenId(idInvoice, 'Invalid invoice id.')
  const response = await action<AdminServiceRemoveResult>(
    'admin_service_remove',
    {
      id_invoice: invoiceId,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminServiceRemoveRefundResult {
  status: string
  refunded: number
}

export async function adminServiceRemoveRefund(
  idInvoice: unknown,
  idempotencyKey?: string,
): Promise<AdminServiceRemoveRefundResult> {
  const invoiceId = requireTokenId(idInvoice, 'Invalid invoice id.')
  const response = await action<AdminServiceRemoveRefundResult>(
    'admin_service_remove_refund',
    {
      id_invoice: invoiceId,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminServiceHardDeleteResult {
  deleted: boolean
}

export async function adminServiceHardDelete(
  idInvoice: unknown,
  idempotencyKey?: string,
): Promise<AdminServiceHardDeleteResult> {
  const invoiceId = requireTokenId(idInvoice, 'Invalid invoice id.')
  const response = await action<AdminServiceHardDeleteResult>(
    'admin_service_hard_delete',
    {
      id_invoice: invoiceId,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminRemoveRequestDecideOptions {
  /** Approve pole only: true = credit (pro-rata, or manual amount when given); false/absent = approve with no credit. */
  refund?: boolean
  /** Approve pole only: manual refund amount; requires refund === true. */
  amount?: unknown
  /** Reject pole only: stored as the request description replacement; omitted entirely when absent or blank. */
  reason?: unknown
}

export async function adminRemoveRequestDecide(
  idInvoice: unknown,
  decision: unknown,
  options: AdminRemoveRequestDecideOptions = {},
  idempotencyKey?: string,
): Promise<AdminRemoveRequestDecideResult> {
  const invoiceId = requireTokenId(idInvoice, 'Invalid invoice id.')
  if (decision !== 'approve' && decision !== 'reject') {
    fail('Invalid decision.')
  }
  const cleanDecision = decision as 'approve' | 'reject'
  let manualAmount: number | undefined
  let rejectReason = ''
  if (cleanDecision === 'reject') {
    rejectReason = typeof options.reason === 'string' ? options.reason.trim() : ''
    if (rejectReason.length > MAX_TEXT) fail('Invalid reason.')
  } else {
    const amountPresent =
      options.amount !== undefined &&
      options.amount !== null &&
      !(typeof options.amount === 'string' && options.amount.trim() === '')
    if (amountPresent && options.refund !== true) {
      fail('A manual refund amount requires refund.')
    }
    manualAmount = amountPresent
      ? requireNonNegativeInt(options.amount, 'Invalid refund amount.')
      : undefined
  }
  const response = await action<AdminRemoveRequestDecideResult>(
    'admin_remove_request_decide',
    {
      id_invoice: invoiceId,
      decision: cleanDecision,
      ...(cleanDecision === 'approve' ? { refund: options.refund === true } : {}),
      ...(manualAmount !== undefined ? { amount: manualAmount } : {}),
      ...(rejectReason ? { reason: rejectReason } : {}),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminReceiptConfirmResult {
  delivered: boolean
}

export async function adminReceiptConfirm(
  receiptIdValue: unknown,
  idempotencyKey?: string,
): Promise<AdminReceiptConfirmResult> {
  const receiptId = requireTokenId(receiptIdValue, 'Invalid receipt id.')
  const response = await action<AdminReceiptConfirmResult>(
    'admin_receipt_confirm',
    {
      receipt_id: receiptId,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminReceiptRejectResult {
  status: string
}

export async function adminReceiptReject(
  receiptIdValue: unknown,
  reason?: unknown,
  idempotencyKey?: string,
): Promise<AdminReceiptRejectResult> {
  const receiptId = requireTokenId(receiptIdValue, 'Invalid receipt id.')
  const cleanReason = typeof reason === 'string' ? reason.trim() : ''
  const response = await action<AdminReceiptRejectResult>(
    'admin_receipt_reject',
    {
      receipt_id: receiptId,
      ...(cleanReason ? { reason: cleanReason } : {}),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminReceiptOverrideResult {
  delivered: boolean
}

export async function adminReceiptOverride(
  receiptIdValue: unknown,
  amount: unknown,
  reason: unknown,
  idempotencyKey?: string,
): Promise<AdminReceiptOverrideResult> {
  const receiptId = requireTokenId(receiptIdValue, 'Invalid receipt id.')
  const cleanAmount = requirePositiveInt(amount, 'Invalid amount.')
  const cleanReason = requireReason(reason)
  const response = await action<AdminReceiptOverrideResult>(
    'admin_receipt_override',
    {
      receipt_id: receiptId,
      amount: cleanAmount,
      reason: cleanReason,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminReceiptRefundHeldResult {
  receipt_id: string
  refunded: number
}

export async function adminReceiptRefundHeld(
  receiptIdValue: unknown,
  idempotencyKey?: string,
): Promise<AdminReceiptRefundHeldResult> {
  const receiptId = requireTokenId(receiptIdValue, 'Invalid receipt id.')
  const response = await action<AdminReceiptRefundHeldResult>(
    'admin_receipt_refund_held',
    {
      receipt_id: receiptId,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}
