import { ApiError, action } from './api'
import { newIdempotencyKey } from './buying'
import type {
  AdminAccount,
  AdminAdvancedSettingsGroup,
  AdminAdvancedSettingsSetResult,
  AdminAgentCredentials,
  AdminAgentRequestDecideResult,
  AdminAgentRoleSetResult,
  AdminAgentSaleLimits,
  AdminAgentUpdateResult,
  AdminBotTextLang,
  AdminBroadcastCancelResult,
  AdminBroadcastPreview,
  AdminBroadcastSendResult,
  AdminCard,
  AdminCardSettings,
  AdminCardShowcardResult,
  AdminChangeLocationLimits,
  AdminChannelExemptResult,
  AdminCronStatus,
  AdminCronTimes,
  AdminDepartment,
  AdminDepartmentDeleteResult,
  AdminDepositSettings,
  AdminExportResult,
  AdminGatewayCredentials,
  AdminImportDecideResult,
  AdminKeyboardData,
  AdminLocationResetResult,
  AdminManualConfigAddResult,
  AdminManualConfigDeleteResult,
  AdminManualConfigUpdateResult,
  AdminManualOrderResult,
  AdminMassBalanceResult,
  AdminPanelCredentials,
  AdminPanelBackupDeleteResult,
  AdminPanelDeleteResult,
  AdminPanelDetail,
  AdminPanelInboundsClearResult,
  AdminPanelMigrateBatch,
  AdminPanelMigrateDryRun,
  AdminPanelMigrateItem,
  AdminPanelMigrateLiveResult,
  AdminPanelSummary,
  AdminReceiptDeleteResult,
  AdminRemoveRequestDecideResult,
  AdminRewardsSettingKey,
  AdminRewardsSettings,
  AdminSettingsGroup,
  AdminShopSettings,
  AdminSmartCancelResult,
  AdminSmartRuleDeleteResult,
  AdminSmartRuleRunResult,
  AdminSmartRuleSummary,
  AdminTestLimits,
  AdminUserCardBatchResult,
  AdminUserCardVisibilityResult,
  AdminUserTestLimitResult,
  AdminUserTransferResult,
} from './types'

/**
 * Administrator mutations for the admin section. Every value coming from a
 * route, a DTO row or a form is coerced to a bounded scalar before it is
 * sent - the PHP handlers read scalars only, so arrays/objects or oversized
 * strings must never reach them. Invalid ids and amounts throw ApiError
 * pre-request, mirroring service-actions.ts.
 *
 * Idempotency: Phase 1 mutations each send a fresh idempotency_key generated
 * here (one per call). Phase 2A keyed mutations accept an optional key for the
 * caller's per-attempt retry reuse; unkeyed Phase 2A mutations send no key. A
 * caller retrying the same attempt may pass its stored key as the trailing
 * argument instead; the server scopes claims by actor, action and key only
 * (never the payload), so a stored key must only be reused for the exact same
 * payload. The mutation layer in the admin screens owns per-attempt key reuse.
 *
 * id_invoice and receipt_id are scalar-string tokens (hex), passed through
 * verbatim as strings - never numeric-cast.
 */

const MAX_REASON = 255
const MAX_TEXT = 4096
const MAX_TOKEN = 200
const MAX_PANEL_NAME = 200
const MAX_CONFIGS_TEXT = 200_000
const MAX_CONFIG_CONTENT = 60_000
const MAX_PRODUCT_CODE = 100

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

/** Raw multi-record config text: kept verbatim (never truncated), bounded. */
function requireConfigsText(value: unknown): string {
  if (typeof value !== 'string') fail('Config text is required.')
  const clean = value.trim()
  if (!clean || clean.length > MAX_CONFIGS_TEXT) fail('Config text is required.')
  return value
}

/** One stored config record: trimmed, non-empty, bounded to the column. */
function requireConfigContent(value: unknown): string {
  const clean = typeof value === 'string' ? value.trim() : ''
  if (!clean || clean.length > MAX_CONFIG_CONTENT) fail('Config content is required.')
  return clean
}

/** Product code from the shop catalog (opaque short token, server cap 100). */
function requireProductCode(value: unknown): string {
  const clean = guardText(value, MAX_PRODUCT_CODE)
  if (!clean) fail('Invalid product code.')
  return clean
}

const MAX_ORDER_NOTE = 500

/** Panel service username: lowercased ASCII word, 3-32 chars (bot regex). */
function requireServiceUsername(value: unknown): string {
  const clean = typeof value === 'string' ? value.trim().toLowerCase() : ''
  if (!/^[a-z0-9_]{3,32}$/.test(clean)) fail('Invalid service username.')
  return clean
}

/** Charge mode allow-list: pay from the wallet or create for free. */
function requireOrderMode(value: unknown): 'pay' | 'free' {
  if (value !== 'pay' && value !== 'free') fail('Invalid charge mode.')
  return value
}

/** Optional invoice note, trimmed and bounded to the column. */
function requireOrderNote(value: unknown): string {
  const clean = typeof value === 'string' ? value.trim() : ''
  if (clean.length > MAX_ORDER_NOTE) fail('Note is too long.')
  return clean
}

const ADMIN_RULES = ['administrator', 'Seller', 'support'] as const

/** Positive safe-integer admin id from a number or a decimal string. */
function requireAccountId(value: unknown): string {
  const clean = typeof value === 'string' ? value.trim()
    : typeof value === 'number' && Number.isSafeInteger(value) && value > 0 ? String(value)
    : ''
  if (!/^[1-9]\d{0,19}$/.test(clean)) fail('Invalid admin id.')
  return clean
}

/** Bot user id: digits only, bounded to the narrowest moved column. */
function requireTransferUserId(value: unknown, label: string): string {
  const clean = typeof value === 'string' ? value.trim() : ''
  if (!/^[1-9]\d{0,99}$/.test(clean)) fail(label)
  return clean
}

/** Preview state token: 64 lowercase hex chars. */
function requirePlanToken(value: unknown): string {
  const clean = typeof value === 'string' ? value.trim() : ''
  if (!/^[a-f0-9]{64}$/.test(clean)) fail('Invalid transfer plan.')
  return clean
}

/** Admin rule from the fixed allow-list. */
function requireAdminRule(value: unknown): string {
  const clean = guardText(value, 32)
  if (!(ADMIN_RULES as readonly string[]).includes(clean)) fail('Invalid admin rule.')
  return clean
}

const CARD_SCOPES = ['all', 'non_agents', 'setting_only'] as const
const CARD_ROLES = ['f', 'n', 'n2', 'allusers'] as const
const CARD_SETTING_KEYS = ['support_username', 'support_id', 'offline_pv', 'card_min', 'card_max'] as const

function requireCardNumber(value: unknown): string {
  const clean = typeof value === 'string' ? value.trim() : ''
  if (!/^\d{6,32}$/.test(clean)) fail('Invalid card number.')
  return clean
}

function requireCardRef(value: unknown): string {
  const clean = typeof value === 'string' ? value.trim() : ''
  if (!/^[a-f0-9]{64}$/.test(clean)) fail('Invalid card reference.')
  return clean
}

function requireCardHandle(value: unknown): string {
  const clean = guardText(value, 64)
  if (!/^@?[A-Za-z0-9_]{1,64}$/.test(clean)) fail('Invalid support username.')
  return clean
}

const MAX_SETTING_INT = 2147483647
const REWARD_SETTING_KEYS: readonly AdminRewardsSettingKey[] = [
  'lottery_enabled',
  'lottery_agent_enabled',
  'lottery_prize_one',
  'lottery_prize_two',
  'lottery_prize_three',
  'wheel_first_purchase_enabled',
  'wheel_agent_enabled',
  'wheel_dice_enabled',
  'wheel_prize',
  'affiliate_commission_enabled',
  'affiliate_first_buy_enabled',
  'affiliate_start_gift_enabled',
  'affiliate_commission_percent',
  'affiliate_start_gift_amount',
  'affiliate_referral_enabled',
  'affiliate_referral_threshold',
  'affiliate_referral_volume',
  'affiliate_referral_time',
  'affiliate_banner_media',
  'affiliate_banner_text',
] as const
const REWARD_BOOL_KEYS = ['lottery_enabled', 'lottery_agent_enabled', 'wheel_first_purchase_enabled', 'wheel_agent_enabled', 'wheel_dice_enabled', 'affiliate_commission_enabled', 'affiliate_first_buy_enabled', 'affiliate_start_gift_enabled', 'affiliate_referral_enabled'] as const
const REWARD_INT_KEYS = ['lottery_prize_one', 'lottery_prize_two', 'lottery_prize_three', 'wheel_prize', 'affiliate_commission_percent', 'affiliate_start_gift_amount', 'affiliate_referral_threshold', 'affiliate_referral_volume', 'affiliate_referral_time'] as const

function requireSettingInt(value: unknown, label: string, max = MAX_SETTING_INT): number {
  const clean = requireNonNegativeInt(value, label)
  if (clean > max) fail(label)
  return clean
}

function requireRewardKey(value: unknown): AdminRewardsSettingKey {
  const clean = guardText(value, 64)
  if (!(REWARD_SETTING_KEYS as readonly string[]).includes(clean)) fail('Invalid rewards setting key.')
  return clean as AdminRewardsSettingKey
}

function requireRewardValue(key: AdminRewardsSettingKey, value: unknown): boolean | number | string {
  if ((REWARD_BOOL_KEYS as readonly string[]).includes(key)) {
    if (typeof value !== 'boolean') fail('Invalid rewards setting.')
    return value
  }
  if ((REWARD_INT_KEYS as readonly string[]).includes(key)) {
    return requireSettingInt(value, 'Invalid rewards setting.', key === 'affiliate_commission_percent' ? 100 : MAX_SETTING_INT)
  }
  if (typeof value !== 'string') fail('Invalid rewards text.')
  const clean = value.trim()
  const max = key === 'affiliate_banner_media' ? 300 : 1024
  if (clean.length > max) fail('Invalid rewards text.')
  return clean
}

const SMART_SEGMENTS = ['newuser', 'away', 'active', 'power', 'expiring', 'expired', 'balance', 'all', 'customer', 'nonecustomer'] as const
const SMART_BUTTONS = ['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'] as const
const SMART_FREQUENCIES = ['once', 'daily', 'weekly', 'monthly'] as const

function requireSmartSegment(value: unknown): string {
  const clean = guardText(value, 50)
  if (!(SMART_SEGMENTS as readonly string[]).includes(clean)) fail('Invalid smart segment.')
  return clean
}

function requireSmartButton(value: unknown): string {
  const clean = guardText(value, 50)
  if (!(SMART_BUTTONS as readonly string[]).includes(clean)) fail('Invalid smart button.')
  return clean
}

function requireSmartFrequency(value: unknown): string {
  const clean = guardText(value, 20)
  if (!(SMART_FREQUENCIES as readonly string[]).includes(clean)) fail('Invalid smart frequency.')
  return clean
}

const BROADCAST_TYPES = ['sendmessage', 'xdaynotmessage', 'unpinmessage'] as const
const BROADCAST_AUDIENCES = ['all', 'customer', 'nonecustomer'] as const
const BROADCAST_AGENTS = ['all', 'f', 'n', 'n2'] as const

function requireBroadcastType(value: unknown): string {
  const clean = guardText(value, 50)
  if (!(BROADCAST_TYPES as readonly string[]).includes(clean)) fail('Invalid broadcast type.')
  return clean
}

function requireBroadcastAudience(value: unknown): string {
  const clean = guardText(value, 50)
  if (!(BROADCAST_AUDIENCES as readonly string[]).includes(clean)) fail('Invalid broadcast audience.')
  return clean
}

function requireBroadcastAgent(value: unknown): string {
  const clean = guardText(value, 50)
  if (!(BROADCAST_AGENTS as readonly string[]).includes(clean)) fail('Invalid broadcast agent.')
  return clean
}

const MASS_BALANCE_AGENTS = ['all', 'f', 'n', 'n2'] as const
const MASS_BALANCE_CUSTOMER_TYPES = ['all', 'customer', 'notcustomer'] as const

function requireMassBalanceAgent(value: unknown): string {
  const clean = guardText(value, 20)
  if (!(MASS_BALANCE_AGENTS as readonly string[]).includes(clean)) fail('Invalid agent group.')
  return clean
}

function requireMassBalanceCustomerType(value: unknown): string {
  const clean = guardText(value, 20)
  if (!(MASS_BALANCE_CUSTOMER_TYPES as readonly string[]).includes(clean)) fail('Invalid customer type.')
  return clean
}

const IMPORT_DECISIONS = ['approve', 'deny'] as const

function requireImportDecision(value: unknown): string {
  const clean = guardText(value, 20)
  if (!(IMPORT_DECISIONS as readonly string[]).includes(clean)) fail('Invalid decision.')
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

// ---------------------------------------------------------------------------
// Phase 2A administrator catalog + support mutations. Payloads mirror the
// frozen snake_case contracts exactly. Only the five destructive/money-moving
// operations take an idempotency key; the other mutations send no key.
// ---------------------------------------------------------------------------

const MAX_ADMIN_TEXT = 2000
const MAX_OPTION_TEXT = 200
const MAX_CODE = 64

function presentValue(value: unknown): boolean {
  return (
    value !== undefined &&
    value !== null &&
    !(typeof value === 'string' && value.trim() === '')
  )
}

function requireAdminText(value: unknown, label: string): string {
  const clean = guardText(value, MAX_ADMIN_TEXT)
  if (!clean) fail(label)
  return clean
}

function optionalAdminText(value: unknown, max: number): string | undefined {
  if (!presentValue(value)) return undefined
  return guardText(value, max)
}

function optionalNonNegativeInt(value: unknown, label: string): number | undefined {
  if (!presentValue(value)) return undefined
  return requireNonNegativeInt(value, label)
}

function requireCode(value: unknown, label: string): string {
  if (typeof value !== 'string') fail(label)
  const clean = value.trim()
  if (
    clean.length < 1 ||
    clean.length > MAX_CODE ||
    !/^[A-Za-z0-9]+$/.test(clean)
  ) {
    fail(label)
  }
  return clean
}

function requireChoice(
  value: unknown,
  allowed: readonly string[],
  label: string,
): string {
  const clean = guardText(value, MAX_OPTION_TEXT)
  if (!allowed.includes(clean)) fail(label)
  return clean
}

function optionalChoice(
  value: unknown,
  allowed: readonly string[],
  label: string,
): string | undefined {
  if (!presentValue(value)) return undefined
  return requireChoice(value, allowed, label)
}

export interface AdminProductCreateInput {
  name: unknown
  price?: unknown
  volume?: unknown
  service_time?: unknown
  location: unknown
  agent?: unknown
  note?: unknown
  data_limit_reset?: unknown
  category?: unknown
}

export interface AdminProductCreateResult {
  id: number
}

export async function adminProductCreate(
  input: AdminProductCreateInput,
): Promise<AdminProductCreateResult> {
  const name = requireAdminText(input.name, 'Invalid product name.')
  const location = requirePanelName(input.location)
  const price = optionalNonNegativeInt(input.price, 'Invalid price.')
  const volume = optionalNonNegativeInt(input.volume, 'Invalid volume.')
  const serviceTime = optionalNonNegativeInt(input.service_time, 'Invalid service time.')
  const agent = optionalChoice(input.agent, ['f', 'n', 'n2'], 'Invalid agent.')
  const note = optionalAdminText(input.note, MAX_ADMIN_TEXT)
  const dataLimitReset = optionalAdminText(input.data_limit_reset, MAX_OPTION_TEXT)
  const category = optionalAdminText(input.category, MAX_ADMIN_TEXT)
  const response = await action<AdminProductCreateResult>(
    'admin_product_create',
    {
      name,
      ...(price !== undefined ? { price } : {}),
      ...(volume !== undefined ? { volume } : {}),
      ...(serviceTime !== undefined ? { service_time: serviceTime } : {}),
      location,
      ...(agent !== undefined ? { agent } : {}),
      ...(note !== undefined ? { note } : {}),
      ...(dataLimitReset !== undefined ? { data_limit_reset: dataLimitReset } : {}),
      ...(category !== undefined ? { category } : {}),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminProductUpdateInput {
  name?: unknown
  price?: unknown
  volume?: unknown
  service_time?: unknown
  location?: unknown
  agent?: unknown
  note?: unknown
  data_limit_reset?: unknown
  category?: unknown
  limit_ip?: unknown
}

export interface AdminProductUpdateResult {
  changed: string[]
}

export async function adminProductUpdate(
  productId: unknown,
  input: AdminProductUpdateInput,
): Promise<AdminProductUpdateResult> {
  const id = requirePositiveInt(productId, 'Invalid product id.')
  const updates: {
    name?: string
    price?: number
    volume?: number
    service_time?: number
    location?: string
    agent?: string
    note?: string
    data_limit_reset?: string
    category?: string
    limit_ip?: number
  } = {}
  if (input.name !== undefined) {
    updates.name = requireAdminText(input.name, 'Invalid product name.')
  }
  const price = optionalNonNegativeInt(input.price, 'Invalid price.')
  if (price !== undefined) updates.price = price
  const volume = optionalNonNegativeInt(input.volume, 'Invalid volume.')
  if (volume !== undefined) updates.volume = volume
  const serviceTime = optionalNonNegativeInt(input.service_time, 'Invalid service time.')
  if (serviceTime !== undefined) updates.service_time = serviceTime
  if (input.location !== undefined) {
    updates.location = requirePanelName(input.location)
  }
  if (input.agent !== undefined) {
    updates.agent = optionalChoice(input.agent, ['f', 'n', 'n2'], 'Invalid agent.') ?? 'f'
  }
  if (input.note !== undefined) {
    updates.note = guardText(input.note, MAX_ADMIN_TEXT)
  }
  if (input.data_limit_reset !== undefined) {
    updates.data_limit_reset = guardText(input.data_limit_reset, 100)
  }
  if (input.category !== undefined) {
    updates.category = guardText(input.category, MAX_ADMIN_TEXT)
  }
  const limitIp = optionalNonNegativeInt(input.limit_ip, 'Invalid IP limit.')
  if (limitIp !== undefined) updates.limit_ip = limitIp
  if (Object.keys(updates).length === 0) {
    fail('At least one product field is required.')
  }
  const response = await action<AdminProductUpdateResult>(
    'admin_product_update',
    { product_id: id, ...updates },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminProductDeleteResult {
  deleted: boolean
}

export async function adminProductDelete(
  productId: unknown,
  idempotencyKey?: string,
): Promise<AdminProductDeleteResult> {
  const id = requirePositiveInt(productId, 'Invalid product id.')
  const response = await action<AdminProductDeleteResult>(
    'admin_product_delete',
    {
      product_id: id,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export type AdminProductToggleField = 'sale' | 'first_purchase'

export interface AdminProductToggleResult {
  field: AdminProductToggleField
  value: string
}

export async function adminProductToggle(
  productId: unknown,
  field: unknown,
  enabled: boolean,
): Promise<AdminProductToggleResult> {
  const id = requirePositiveInt(productId, 'Invalid product id.')
  if (field !== 'sale' && field !== 'first_purchase') {
    fail('Invalid toggle field.')
  }
  if (typeof enabled !== 'boolean') fail('Invalid toggle state.')
  const response = await action<AdminProductToggleResult>(
    'admin_product_toggle',
    { product_id: id, field: field as AdminProductToggleField, enabled },
    { method: 'POST' },
  )
  return response.obj
}

export type AdminProductsGroupPriceDirection = 'increase' | 'decrease'
export type AdminProductsGroupPriceMode = 'static' | 'percent'

export interface AdminProductsGroupPriceInput {
  panel_name: unknown
  agent: unknown
  direction: unknown
  mode?: unknown
  amount: unknown
}

export interface AdminProductsGroupPriceResult {
  affected: number
}

export async function adminProductsGroupPrice(
  input: AdminProductsGroupPriceInput,
  idempotencyKey?: string,
): Promise<AdminProductsGroupPriceResult> {
  const panelName = requirePanelName(input.panel_name)
  const agent = requireChoice(input.agent, ['f', 'n', 'n2'], 'Invalid agent.')
  if (input.direction !== 'increase' && input.direction !== 'decrease') {
    fail('Invalid price direction.')
  }
  const direction = input.direction as AdminProductsGroupPriceDirection
  const mode = optionalChoice(input.mode, ['static', 'percent'], 'Invalid price mode.')
  if (direction === 'decrease' && mode === 'percent') {
    fail('Percent mode only supports increase.')
  }
  const amount = requirePositiveInt(input.amount, 'Invalid amount.')
  const response = await action<AdminProductsGroupPriceResult>(
    'admin_products_group_price',
    {
      panel_name: panelName,
      agent,
      direction,
      ...(mode !== undefined ? { mode } : {}),
      amount,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminCategoryCreateResult {
  id: number
}

export async function adminCategoryCreate(
  remark: unknown,
): Promise<AdminCategoryCreateResult> {
  const cleanRemark = requireAdminText(remark, 'Invalid category remark.')
  const response = await action<AdminCategoryCreateResult>(
    'admin_category_create',
    { remark: cleanRemark },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminCategoryUpdateResult {
  remark: string
}

export async function adminCategoryUpdate(
  categoryId: unknown,
  remark: unknown,
): Promise<AdminCategoryUpdateResult> {
  const id = requirePositiveInt(categoryId, 'Invalid category id.')
  const cleanRemark = requireAdminText(remark, 'Invalid category remark.')
  const response = await action<AdminCategoryUpdateResult>(
    'admin_category_update',
    { category_id: id, remark: cleanRemark },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminCategoryDeleteResult {
  deleted: boolean
}

export async function adminCategoryDelete(
  categoryId: unknown,
  idempotencyKey?: string,
): Promise<AdminCategoryDeleteResult> {
  const id = requirePositiveInt(categoryId, 'Invalid category id.')
  const response = await action<AdminCategoryDeleteResult>(
    'admin_category_delete',
    {
      category_id: id,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminGiftCodeCreateResult {
  id: number
}

export async function adminGiftCodeCreate(
  code: unknown,
  price: unknown,
  limitUse: unknown,
): Promise<AdminGiftCodeCreateResult> {
  const cleanCode = requireCode(code, 'Invalid gift code.')
  const cleanPrice = requireNonNegativeInt(price, 'Invalid price.')
  const cleanLimitUse = requireNonNegativeInt(limitUse, 'Invalid usage limit.')
  const response = await action<AdminGiftCodeCreateResult>(
    'admin_giftcodes_create',
    { code: cleanCode, price: cleanPrice, limit_use: cleanLimitUse },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminGiftCodeDeleteResult {
  deleted: boolean
}

export async function adminGiftCodeDelete(
  giftcodeId: unknown,
  idempotencyKey?: string,
): Promise<AdminGiftCodeDeleteResult> {
  const id = requirePositiveInt(giftcodeId, 'Invalid gift code id.')
  const response = await action<AdminGiftCodeDeleteResult>(
    'admin_giftcodes_delete',
    {
      giftcode_id: id,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminDiscountCreateInput {
  code: unknown
  percent: unknown
  limit_use: unknown
  agent?: unknown
  use_first?: unknown
  use_user?: unknown
  product_code?: unknown
  panel_code?: unknown
  hours?: unknown
  type?: unknown
}

export interface AdminDiscountCreateResult {
  id: number
}

function optionalUseFirst(value: unknown): '0' | '1' | undefined {
  if (!presentValue(value)) return undefined
  if (typeof value === 'boolean') return value ? '1' : '0'
  if (typeof value === 'number' && (value === 0 || value === 1)) {
    return value === 1 ? '1' : '0'
  }
  if (typeof value === 'string') {
    const clean = value.trim()
    if (clean === '0' || clean === '1') return clean
  }
  return fail('Invalid first-purchase flag.')
}

export async function adminDiscountCreate(
  input: AdminDiscountCreateInput,
): Promise<AdminDiscountCreateResult> {
  const code = requireCode(input.code, 'Invalid discount code.')
  const percent = requirePositiveInt(input.percent, 'Invalid discount percent.')
  if (percent > 100) fail('Invalid discount percent.')
  const limitUse = requireNonNegativeInt(input.limit_use, 'Invalid usage limit.')
  const agent = optionalChoice(
    input.agent,
    ['f', 'n', 'n2', 'allusers'],
    'Invalid agent.',
  )
  const useFirst = optionalUseFirst(input.use_first)
  const useUser = optionalNonNegativeInt(input.use_user, 'Invalid user limit.')
  const productCode = optionalAdminText(input.product_code, MAX_OPTION_TEXT)
  const panelCode = optionalAdminText(input.panel_code, MAX_OPTION_TEXT)
  const hours = optionalNonNegativeInt(input.hours, 'Invalid hours.')
  const type = optionalChoice(input.type, ['buy', 'extend', 'all'], 'Invalid discount type.')
  const response = await action<AdminDiscountCreateResult>(
    'admin_discounts_create',
    {
      code,
      percent,
      limit_use: limitUse,
      ...(agent !== undefined ? { agent } : {}),
      ...(useFirst !== undefined ? { use_first: useFirst } : {}),
      ...(useUser !== undefined ? { use_user: useUser } : {}),
      ...(productCode !== undefined ? { product_code: productCode } : {}),
      ...(panelCode !== undefined ? { panel_code: panelCode } : {}),
      ...(hours !== undefined ? { hours } : {}),
      ...(type !== undefined ? { type } : {}),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminDiscountUpdateInput {
  hours?: unknown
  limit_use?: unknown
}

export interface AdminDiscountUpdateResult {
  changed: string[]
}

export async function adminDiscountUpdate(
  discountId: unknown,
  input: AdminDiscountUpdateInput,
): Promise<AdminDiscountUpdateResult> {
  const id = requirePositiveInt(discountId, 'Invalid discount id.')
  const hours = optionalNonNegativeInt(input.hours, 'Invalid hours.')
  const limitUse = optionalNonNegativeInt(input.limit_use, 'Invalid usage limit.')
  if (hours === undefined && limitUse === undefined) {
    fail('At least one discount field is required.')
  }
  const response = await action<AdminDiscountUpdateResult>(
    'admin_discounts_update',
    {
      discount_id: id,
      ...(hours !== undefined ? { hours } : {}),
      ...(limitUse !== undefined ? { limit_use: limitUse } : {}),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminDiscountDeleteResult {
  deleted: boolean
}

export async function adminDiscountDelete(
  discountId: unknown,
  idempotencyKey?: string,
): Promise<AdminDiscountDeleteResult> {
  const id = requirePositiveInt(discountId, 'Invalid discount id.')
  const response = await action<AdminDiscountDeleteResult>(
    'admin_discounts_delete',
    {
      discount_id: id,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminTicketReplyResult {
  tracking: string
  status: string
}

export async function adminTicketReply(
  tracking: unknown,
  text: unknown,
): Promise<AdminTicketReplyResult> {
  const cleanTracking = requireTokenId(tracking, 'Invalid ticket tracking.')
  const cleanText = guardText(text, MAX_TEXT)
  if (!cleanText) fail('Reply text is required.')
  const response = await action<AdminTicketReplyResult>(
    'admin_ticket_reply',
    { tracking: cleanTracking, text: cleanText },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminTicketCloseResult {
  tracking: string
  status: string
}

export async function adminTicketClose(
  tracking: unknown,
): Promise<AdminTicketCloseResult> {
  const cleanTracking = requireTokenId(tracking, 'Invalid ticket tracking.')
  const response = await action<AdminTicketCloseResult>(
    'admin_ticket_close',
    { tracking: cleanTracking },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminSettingsSetResult {
  group: AdminSettingsGroup
  key: string
  enabled: boolean
}

export async function adminSettingsSet(
  group: unknown,
  key: unknown,
  enabled: unknown,
): Promise<AdminSettingsSetResult> {
  const cleanGroup = guardText(group, 64)
  const cleanKey = guardText(key, 64)
  if (!cleanGroup || !cleanKey) fail('Invalid settings change.')
  if (typeof enabled !== 'boolean') fail('Invalid toggle state.')
  const response = await action<AdminSettingsSetResult>(
    'admin_settings_set',
    { group: cleanGroup, key: cleanKey, enabled },
    { method: 'POST' },
  )
  return response.obj
}

const ADVANCED_SETTING_GROUPS = ['browser', 'runtime', 'security_ips', 'security_password', 'gateway'] as const

export async function adminAdvancedSettingsSet(
  group: AdminAdvancedSettingsGroup,
  fields: Record<string, string | number | boolean>,
): Promise<AdminAdvancedSettingsSetResult> {
  if (!ADVANCED_SETTING_GROUPS.includes(group)) fail('Invalid settings group.')
  const payload: Record<string, string | number | boolean> = { group }
  for (const [key, value] of Object.entries(fields)) {
    if (!/^[a-z_]{1,40}$/.test(key)) fail('Invalid settings field.')
    if (typeof value === 'string') {
      // A mask-prefixed string means stale UI state, never a real value; reject
      // it for every field (the server additionally rejects it on secret fields).
      if (value.length > 4000 || value.startsWith('••••')) fail('Invalid settings value.')
      payload[key] = value
    } else if (typeof value === 'number') {
      if (!Number.isFinite(value) || value < 0) fail('Invalid settings value.')
      payload[key] = Math.trunc(value)
    } else if (typeof value === 'boolean') {
      payload[key] = value
    } else {
      fail('Invalid settings value.')
    }
  }
  const response = await action<AdminAdvancedSettingsSetResult>(
    'admin_advanced_settings_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminBotTextSetResult {
  lang: AdminBotTextLang
  key: string
  overridden: boolean
  value: string
}

export async function adminBotTextSet(
  lang: unknown,
  key: unknown,
  text: unknown,
): Promise<AdminBotTextSetResult> {
  if (lang !== 'fa' && lang !== 'en' && lang !== 'ru' && lang !== 'zh') {
    fail('Invalid language.')
  }
  const cleanKey = requireTokenId(key, 'Invalid bot text key.')
  const cleanText = guardText(text, 4096)
  if (!cleanText) fail('Text is required.')
  const response = await action<AdminBotTextSetResult>(
    'admin_bot_texts_set',
    { lang, key: cleanKey, text: cleanText },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminArticleCreateInput {
  name: unknown
  category?: unknown
  type_media?: unknown
  media?: unknown
  description?: unknown
}

export type AdminArticleUpdateInput = Partial<AdminArticleCreateInput>

export interface AdminArticleCreateResult {
  id: number
}

export interface AdminArticleUpdateResult {
  changed: string[]
}

export interface AdminArticleDeleteResult {
  deleted: boolean
}

export async function adminArticleCreate(
  input: AdminArticleCreateInput,
): Promise<AdminArticleCreateResult> {
  const name = guardText(input.name, 150)
  if (!name) fail('Article name is required.')
  const payload: {
    name: string
    category?: string
    type_media?: string
    media?: string
    description?: string
  } = { name }
  if (input.category !== undefined) {
    payload.category = guardText(input.category, 150)
  }
  if (input.type_media !== undefined) {
    const typeMedia = guardText(input.type_media, 16)
    if (
      typeMedia &&
      !['text', 'photo', 'video', 'document'].includes(typeMedia)
    ) {
      fail('Invalid article media type.')
    }
    payload.type_media = typeMedia
  }
  if (input.media !== undefined) {
    payload.media = guardText(input.media, 5000)
  }
  if (input.description !== undefined) {
    payload.description = guardText(input.description, 10000)
  }
  const response = await action<AdminArticleCreateResult>(
    'admin_article_create',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export async function adminArticleUpdate(
  articleId: unknown,
  input: AdminArticleUpdateInput,
): Promise<AdminArticleUpdateResult> {
  const id = requirePositiveInt(articleId, 'Invalid article id.')
  const updates: {
    name?: string
    category?: string
    type_media?: string
    media?: string
    description?: string
  } = {}
  if (input.name !== undefined) {
    const name = guardText(input.name, 150)
    if (!name) fail('Article name is required.')
    updates.name = name
  }
  if (input.category !== undefined) {
    updates.category = guardText(input.category, 150)
  }
  if (input.type_media !== undefined) {
    const typeMedia = guardText(input.type_media, 16)
    if (
      typeMedia &&
      !['text', 'photo', 'video', 'document'].includes(typeMedia)
    ) {
      fail('Invalid article media type.')
    }
    updates.type_media = typeMedia
  }
  if (input.media !== undefined) {
    updates.media = guardText(input.media, 5000)
  }
  if (input.description !== undefined) {
    updates.description = guardText(input.description, 10000)
  }
  if (Object.keys(updates).length === 0) {
    fail('At least one article field is required.')
  }
  const response = await action<AdminArticleUpdateResult>(
    'admin_article_update',
    { article_id: id, ...updates },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminArticleDelete(
  articleId: unknown,
  idempotencyKey?: string,
): Promise<AdminArticleDeleteResult> {
  const id = requirePositiveInt(articleId, 'Invalid article id.')
  const response = await action<AdminArticleDeleteResult>(
    'admin_article_delete',
    {
      article_id: id,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminAppButtonUpdateInput {
  name?: unknown
  link?: unknown
}

export interface AdminAppButtonCreateResult {
  id: number
}

export interface AdminAppButtonUpdateResult {
  changed: string[]
}

export interface AdminAppButtonDeleteResult {
  deleted: boolean
}

export async function adminAppButtonCreate(
  name: unknown,
  link: unknown,
): Promise<AdminAppButtonCreateResult> {
  const cleanName = guardText(name, 200)
  const cleanLink = guardText(link, 200)
  if (!cleanName) fail('Button name is required.')
  if (!cleanLink) fail('Button link is required.')
  const response = await action<AdminAppButtonCreateResult>(
    'admin_app_button_create',
    { name: cleanName, link: cleanLink },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminAppButtonUpdate(
  buttonId: unknown,
  input: AdminAppButtonUpdateInput,
): Promise<AdminAppButtonUpdateResult> {
  const id = requirePositiveInt(buttonId, 'Invalid button id.')
  const updates: { name?: string; link?: string } = {}
  if (input.name !== undefined) {
    const cleanName = guardText(input.name, 200)
    if (!cleanName) fail('Button name is required.')
    updates.name = cleanName
  }
  if (input.link !== undefined) {
    const cleanLink = guardText(input.link, 200)
    if (!cleanLink) fail('Button link is required.')
    updates.link = cleanLink
  }
  if (Object.keys(updates).length === 0) {
    fail('At least one button field is required.')
  }
  const response = await action<AdminAppButtonUpdateResult>(
    'admin_app_button_update',
    { button_id: id, ...updates },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminAppButtonDelete(
  buttonId: unknown,
  idempotencyKey?: string,
): Promise<AdminAppButtonDeleteResult> {
  const id = requirePositiveInt(buttonId, 'Invalid button id.')
  const response = await action<AdminAppButtonDeleteResult>(
    'admin_app_button_delete',
    {
      button_id: id,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminChannelCreateInput {
  link: unknown
  remark: unknown
  linkjoin: unknown
}

export interface AdminChannelCreateResult {
  link: string
}

export interface AdminChannelDeleteResult {
  deleted: boolean
}

export async function adminChannelCreate(
  input: AdminChannelCreateInput,
): Promise<AdminChannelCreateResult> {
  const cleanLink = guardText(input.link, 200)
  const cleanRemark = guardText(input.remark, 200)
  const cleanLinkjoin = guardText(input.linkjoin, 200)
  if (!cleanLink) fail('Channel link is required.')
  if (!cleanRemark) fail('Channel remark is required.')
  if (!cleanLinkjoin) fail('Channel join link is required.')
  const response = await action<AdminChannelCreateResult>(
    'admin_channel_create',
    { link: cleanLink, remark: cleanRemark, linkjoin: cleanLinkjoin },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminChannelDelete(
  link: unknown,
  idempotencyKey?: string,
): Promise<AdminChannelDeleteResult> {
  const cleanLink = requireTokenId(link, 'Invalid channel link.')
  const response = await action<AdminChannelDeleteResult>(
    'admin_channel_delete',
    {
      link: cleanLink,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminReportChannelSetResult {
  channel_id: string
  topics_synced: boolean
}

export async function adminReportChannelSet(
  channelId: unknown,
): Promise<AdminReportChannelSetResult> {
  const clean = typeof channelId === 'string' ? channelId.trim() : ''
  if (!/^-?\d{1,20}$/.test(clean) || clean === '0') {
    fail('Invalid report channel id.')
  }
  const response = await action<AdminReportChannelSetResult>(
    'admin_report_channel_set',
    { channel_id: clean },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminAccountCreate(
  idAdmin: unknown,
  rule: unknown,
): Promise<AdminAccount> {
  const response = await action<AdminAccount>(
    'admin_account_create',
    { id_admin: requireAccountId(idAdmin), rule: requireAdminRule(rule) },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminAccountUpdate(
  idAdmin: unknown,
  rule: unknown,
): Promise<AdminAccount> {
  const response = await action<AdminAccount>(
    'admin_account_update',
    { id_admin: requireAccountId(idAdmin), rule: requireAdminRule(rule) },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminAccountDeleteResult {
  deleted: boolean
}

export async function adminAccountDelete(
  idAdmin: unknown,
  idempotencyKey?: string,
): Promise<AdminAccountDeleteResult> {
  const response = await action<AdminAccountDeleteResult>(
    'admin_account_delete',
    {
      id_admin: requireAccountId(idAdmin),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminShopSettingsSet(
  key: unknown,
  value: unknown,
): Promise<AdminShopSettings> {
  const cleanKey = guardText(key, 64)
  if (!cleanKey) fail('Invalid shop setting key.')
  let cleanValue: boolean | number
  if (typeof value === 'boolean') cleanValue = value
  else if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 && value <= 100) cleanValue = value
  else fail('Invalid shop setting value.')
  const response = await action<AdminShopSettings>(
    'admin_shop_settings_set',
    { key: cleanKey, value: cleanValue },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminDepositSettingsSet(
  key: unknown,
  value: unknown,
  role?: unknown,
): Promise<AdminDepositSettings> {
  const cleanKey = guardText(key, 64)
  if (!cleanKey) fail('Invalid deposit setting key.')
  let cleanValue: boolean | number | string
  if (typeof value === 'boolean') cleanValue = value
  else if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0 && value <= 2147483647) cleanValue = value
  else if (typeof value === 'string' && value.trim() && value.trim().length <= 64) cleanValue = value.trim()
  else fail('Invalid deposit setting value.')
  const payload: { key: string; value: boolean | number | string; role?: string } = { key: cleanKey, value: cleanValue }
  if (role !== undefined) {
    const cleanRole = guardText(role, 16)
    if (!['f', 'n', 'n2', 'allusers'].includes(cleanRole)) fail('Invalid deposit role.')
    payload.role = cleanRole
  }
  const response = await action<AdminDepositSettings>(
    'admin_deposit_settings_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export async function adminCardAdd(
  cardNumber: unknown,
  namecard: unknown,
): Promise<AdminCard> {
  const number = requireCardNumber(cardNumber)
  const name = guardText(namecard, 1000)
  if (!name) fail('Card holder is required.')
  const response = await action<AdminCard>(
    'admin_card_add',
    { card_number: number, namecard: name },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminCardDeleteResult {
  deleted: boolean
}

export async function adminCardDelete(
  cardRef: unknown,
  idempotencyKey?: string,
): Promise<AdminCardDeleteResult> {
  const response = await action<AdminCardDeleteResult>(
    'admin_card_delete',
    {
      card_ref: requireCardRef(cardRef),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminCardSettingsSet(
  key: unknown,
  value: unknown,
  role?: unknown,
): Promise<AdminCardSettings> {
  const cleanKey = guardText(key, 64)
  if (!(CARD_SETTING_KEYS as readonly string[]).includes(cleanKey)) fail('Invalid card setting key.')
  let cleanValue: string | boolean | number
  if (cleanKey === 'support_username' || cleanKey === 'support_id') {
    cleanValue = requireCardHandle(value)
  } else if (cleanKey === 'offline_pv') {
    if (typeof value !== 'boolean') fail('Invalid card setting value.')
    cleanValue = value
  } else if (cleanKey === 'card_min' || cleanKey === 'card_max') {
    if (typeof value !== 'number' || !Number.isSafeInteger(value) || value < 0 || value > 2147483647) {
      fail('Invalid card setting value.')
    }
    cleanValue = value
  } else {
    fail('Invalid card setting key.')
  }
  let cleanRole: string | undefined
  if (role !== undefined) {
    cleanRole = guardText(role, 16)
    if (!(CARD_ROLES as readonly string[]).includes(cleanRole)) fail('Invalid card role.')
  } else if (cleanKey === 'card_min') {
    fail('Invalid card role.')
  }
  const payload: { key: string; value: string | boolean | number; role?: string } = { key: cleanKey, value: cleanValue }
  if (cleanRole) payload.role = cleanRole
  const response = await action<AdminCardSettings>(
    'admin_card_settings_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export async function adminCardShowcardSet(
  enabled: unknown,
  scope: unknown,
  idempotencyKey?: string,
): Promise<AdminCardShowcardResult> {
  if (typeof enabled !== 'boolean') fail('Invalid showcard enabled flag.')
  const cleanScope = guardText(scope, 32)
  if (!(CARD_SCOPES as readonly string[]).includes(cleanScope)) fail('Invalid showcard scope.')
  const response = await action<AdminCardShowcardResult>(
    'admin_card_showcard_set',
    {
      enabled,
      scope: cleanScope,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminUserCardVisibility(
  targetUserId: unknown,
  enabled: unknown,
  idempotencyKey?: string,
): Promise<AdminUserCardVisibilityResult> {
  const targetId = requireTargetUserId(targetUserId)
  if (typeof enabled !== 'boolean') fail('Invalid card visibility flag.')
  const response = await action<AdminUserCardVisibilityResult>(
    'admin_user_card_visibility',
    {
      target_user_id: targetId,
      enabled,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminUserCardVisibilityBatch(
  userIds: unknown,
  idempotencyKey?: string,
): Promise<AdminUserCardBatchResult> {
  const cleanIds = guardText(userIds, 4000)
  if (!cleanIds) fail('User ids are required.')
  const response = await action<AdminUserCardBatchResult>(
    'admin_user_card_visibility_batch',
    {
      user_ids: cleanIds,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminTestLimitsSet(
  value: unknown,
  idempotencyKey?: string,
): Promise<AdminTestLimits> {
  const cleanValue = requireSettingInt(value, 'Invalid test limit.')
  const response = await action<AdminTestLimits>(
    'admin_test_limits_set',
    {
      key: 'default_limit',
      value: cleanValue,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminUserTestLimit(
  targetUserId: unknown,
  limit: unknown,
  idempotencyKey?: string,
): Promise<AdminUserTestLimitResult> {
  const targetId = requireTargetUserId(targetUserId)
  const cleanLimit = requireSettingInt(limit, 'Invalid test limit.')
  const response = await action<AdminUserTestLimitResult>(
    'admin_user_test_limit',
    {
      target_user_id: targetId,
      limit: cleanLimit,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminChangeLocationLimitsSet(
  key: unknown,
  value: unknown,
): Promise<AdminChangeLocationLimits> {
  const cleanKey = guardText(key, 16)
  if (!['free', 'all'].includes(cleanKey)) fail('Invalid location limit key.')
  const cleanValue = requireSettingInt(value, 'Invalid location limit.')
  const response = await action<AdminChangeLocationLimits>(
    'admin_change_location_limits_set',
    { key: cleanKey, value: cleanValue },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminUserLocationLimitReset(
  idempotencyKey?: string,
): Promise<AdminLocationResetResult> {
  const response = await action<AdminLocationResetResult>(
    'admin_user_location_limit_reset',
    { idempotency_key: resolveIdempotencyKey(idempotencyKey) },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminRewardsSettingsSet(
  key: unknown,
  value: unknown,
): Promise<AdminRewardsSettings> {
  const cleanKey = requireRewardKey(key)
  const cleanValue = requireRewardValue(cleanKey, value)
  const response = await action<AdminRewardsSettings>(
    'admin_rewards_settings_set',
    { key: cleanKey, value: cleanValue },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminSmartRuleCreate(input: {
  segment: string
  segment_param: number
  message: string
  button: string
  frequency: string
}): Promise<AdminSmartRuleSummary> {
  const segment = requireSmartSegment(input.segment)
  const button = requireSmartButton(input.button)
  const frequency = requireSmartFrequency(input.frequency)
  const message = guardText(input.message, 4096)
  if (!message) fail('A message is required.')
  const segmentParam = requireSettingInt(input.segment_param, 'segment parameter')
  const response = await action<AdminSmartRuleSummary>(
    'admin_smart_rule_create',
    { segment, segment_param: segmentParam, message, button, frequency },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminSmartRuleToggle(
  ruleId: unknown,
  active: unknown,
): Promise<AdminSmartRuleSummary> {
  const id = requirePositiveInt(ruleId, 'rule id')
  if (typeof active !== 'boolean') fail('Invalid active state.')
  const response = await action<AdminSmartRuleSummary>(
    'admin_smart_rule_toggle',
    { rule_id: id, active },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminSmartRuleRun(
  ruleId: unknown,
  idempotencyKey?: string,
): Promise<AdminSmartRuleRunResult> {
  const response = await action<AdminSmartRuleRunResult>(
    'admin_smart_rule_run',
    { rule_id: requirePositiveInt(ruleId, 'rule id'), idempotency_key: resolveIdempotencyKey(idempotencyKey) },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminSmartRuleDelete(
  ruleId: unknown,
  idempotencyKey?: string,
): Promise<AdminSmartRuleDeleteResult> {
  const response = await action<AdminSmartRuleDeleteResult>(
    'admin_smart_rule_delete',
    { rule_id: requirePositiveInt(ruleId, 'rule id'), idempotency_key: resolveIdempotencyKey(idempotencyKey) },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminDepartmentCreate(
  idsupport: unknown,
  name: unknown,
): Promise<AdminDepartment> {
  const cleanId = guardText(idsupport, 20)
  if (!/^\d{1,20}$/.test(cleanId)) fail('Invalid support id.')
  const cleanName = guardText(name, 600)
  if (!cleanName) fail('A department name is required.')
  const response = await action<AdminDepartment>(
    'admin_department_create',
    { idsupport: cleanId, name: cleanName },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminDepartmentDelete(
  departmentId: unknown,
  idempotencyKey?: string,
): Promise<AdminDepartmentDeleteResult> {
  const response = await action<AdminDepartmentDeleteResult>(
    'admin_department_delete',
    { department_id: requirePositiveInt(departmentId, 'department id'), idempotency_key: resolveIdempotencyKey(idempotencyKey) },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminBroadcastPreview(input: {
  type: string
  audience: string
  agent: string
  panel_code: string
  days: number
}): Promise<AdminBroadcastPreview> {
  const response = await action<AdminBroadcastPreview>(
    'admin_broadcast_preview',
    {
      type: requireBroadcastType(input.type),
      audience: requireBroadcastAudience(input.audience),
      agent: requireBroadcastAgent(input.agent),
      panel_code: guardText(input.panel_code, 200) || 'all',
      days: requireSettingInt(input.days, 'days', 3650),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminBroadcastSend(
  input: {
    type: string
    audience: string
    agent: string
    panel_code: string
    days: number
    message: string
    button: string
    pin: boolean
  },
  idempotencyKey?: string,
): Promise<AdminBroadcastSendResult> {
  const cleanMessage = guardText(input.message, 4096)
  if (!cleanMessage.trim()) fail('A message is required.')
  const response = await action<AdminBroadcastSendResult>(
    'admin_broadcast_send',
    {
      type: requireBroadcastType(input.type),
      audience: requireBroadcastAudience(input.audience),
      agent: requireBroadcastAgent(input.agent),
      panel_code: guardText(input.panel_code, 200) || 'all',
      days: requireSettingInt(input.days, 'days', 3650),
      message: cleanMessage,
      button: requireSmartButton(input.button),
      pin: Boolean(input.pin),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminBroadcastCancel(): Promise<AdminBroadcastCancelResult> {
  const response = await action<AdminBroadcastCancelResult>(
    'admin_broadcast_cancel',
    {},
    { method: 'POST' },
  )
  return response.obj
}

export async function adminSmartCancel(): Promise<AdminSmartCancelResult> {
  const response = await action<AdminSmartCancelResult>(
    'admin_smart_cancel',
    {},
    { method: 'POST' },
  )
  return response.obj
}

export async function adminUserChannelExempt(
  targetUserId: unknown,
  idempotencyKey?: string,
): Promise<AdminChannelExemptResult> {
  const response = await action<AdminChannelExemptResult>(
    'admin_user_channel_exempt',
    {
      target_user_id: requireTargetUserId(targetUserId),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminUsersMassBalance(
  input: { amount: unknown; agent: unknown; customer_type: unknown; notify?: boolean },
  idempotencyKey?: string,
): Promise<AdminMassBalanceResult> {
  const amount = requirePositiveInt(input.amount, 'Invalid amount.')
  const agent = requireMassBalanceAgent(input.agent)
  const customerType = requireMassBalanceCustomerType(input.customer_type)
  const response = await action<AdminMassBalanceResult>(
    'admin_users_mass_balance',
    {
      amount,
      agent,
      customer_type: customerType,
      notify: Boolean(input.notify),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminReceiptDelete(
  receiptIdValue: unknown,
  idempotencyKey?: string,
): Promise<AdminReceiptDeleteResult> {
  const response = await action<AdminReceiptDeleteResult>(
    'admin_receipt_delete',
    {
      receipt_id: requireTokenId(receiptIdValue, 'Invalid receipt id.'),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminImportDecide(
  importId: unknown,
  decision: unknown,
  idempotencyKey?: string,
): Promise<AdminImportDecideResult> {
  const response = await action<AdminImportDecideResult>(
    'admin_import_decide',
    {
      import_id: requirePositiveInt(importId, 'Invalid import id.'),
      decision: requireImportDecision(decision),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminManualConfigAdd(
  panelName: unknown,
  productCode: unknown,
  configs: unknown,
  idempotencyKey?: string,
): Promise<AdminManualConfigAddResult> {
  const response = await action<AdminManualConfigAddResult>(
    'admin_manual_config_add',
    {
      panel_name: requirePanelName(panelName),
      product_code: requireProductCode(productCode),
      configs: requireConfigsText(configs),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminManualConfigDelete(
  configId: unknown,
  idempotencyKey?: string,
): Promise<AdminManualConfigDeleteResult> {
  const response = await action<AdminManualConfigDeleteResult>(
    'admin_manual_config_delete',
    {
      config_id: requirePositiveInt(configId, 'Invalid config id.'),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminManualConfigUpdate(
  configId: unknown,
  content: unknown,
  idempotencyKey?: string,
): Promise<AdminManualConfigUpdateResult> {
  const response = await action<AdminManualConfigUpdateResult>(
    'admin_manual_config_update',
    {
      config_id: requirePositiveInt(configId, 'Invalid config id.'),
      content: requireConfigContent(content),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminManualOrderPayload {
  target_user_id: unknown
  panel_name: unknown
  product_id: unknown
  username: unknown
  mode: unknown
  expected_price: unknown
  note?: unknown
}

export async function adminManualOrderCreate(
  payload: AdminManualOrderPayload,
  idempotencyKey?: string,
): Promise<AdminManualOrderResult> {
  const response = await action<AdminManualOrderResult>(
    'admin_manual_order_create',
    {
      target_user_id: requireTargetUserId(payload.target_user_id),
      panel_name: requirePanelName(payload.panel_name),
      product_id: requirePositiveInt(payload.product_id, 'Invalid product id.'),
      username: requireServiceUsername(payload.username),
      mode: requireOrderMode(payload.mode),
      expected_price: requireNonNegativeInt(payload.expected_price, 'Invalid price.'),
      note: requireOrderNote(payload.note),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminUserTransferPayload {
  from_user_id: unknown
  to_user_id: unknown
  confirm_user_id: unknown
  expected_plan: unknown
}

export async function adminUserTransfer(
  payload: AdminUserTransferPayload,
  idempotencyKey?: string,
): Promise<AdminUserTransferResult> {
  const response = await action<AdminUserTransferResult>(
    'admin_user_transfer',
    {
      from_user_id: requireTransferUserId(payload.from_user_id, 'Invalid source account id.'),
      to_user_id: requireTransferUserId(payload.to_user_id, 'Invalid target account id.'),
      confirm_user_id: requireTransferUserId(payload.confirm_user_id, 'Invalid confirmation id.'),
      expected_plan: requirePlanToken(payload.expected_plan),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminPanelUsernameMethodSet(
  panelName: unknown,
  methodUsername: unknown,
  namecustom: unknown,
): Promise<AdminPanelSummary> {
  const cleanPanel = requirePanelName(panelName)
  const method = guardText(methodUsername, 100)
  if (!method) fail('Invalid username method.')
  const cleanNamecustom = guardText(namecustom, 100)
  if (cleanNamecustom && !/^\w{3,32}$/.test(cleanNamecustom)) fail('Invalid username prefix.')
  const response = await action<AdminPanelSummary>(
    'admin_panel_username_method_set',
    {
      panel_name: cleanPanel,
      method_username: method,
      ...(cleanNamecustom ? { namecustom: cleanNamecustom } : {}),
    },
    { method: 'POST' },
  )
  return response.obj
}

export const PANEL_CREDENTIAL_FIELDS = ['url_panel', 'username_panel', 'password_panel', 'secret_code'] as const
export type PanelCredentialField = (typeof PANEL_CREDENTIAL_FIELDS)[number]
/** Column-derived caps (url_panel 2000, username_panel/secret_code 200, password_panel TEXT). */
export const PANEL_CREDENTIAL_MAX: Record<PanelCredentialField, number> = {
  url_panel: 2000,
  username_panel: 200,
  password_panel: 65535,
  secret_code: 200,
}

export async function adminPanelCredentialsSet(
  panelName: unknown,
  values: Partial<Record<PanelCredentialField, string>>,
  clears: Partial<Record<PanelCredentialField, boolean>>,
): Promise<AdminPanelCredentials> {
  const cleanPanel = requirePanelName(panelName)
  const payload: Record<string, string | boolean> = { panel_name: cleanPanel }
  for (const field of PANEL_CREDENTIAL_FIELDS) {
    if (clears[field]) {
      payload[`clear_${field}`] = true
      continue
    }
    const value = values[field]
    if (value === undefined || value.trim() === '') continue
    if (value.trim().startsWith('••••')) fail('Enter a new value, not the masked hint.')
    if (value.length > PANEL_CREDENTIAL_MAX[field]) fail('Credential is too long.')
    payload[field] = value
  }
  if (Object.keys(payload).length === 1) fail('No credential to save.')
  const response = await action<AdminPanelCredentials>(
    'admin_panel_credentials_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminPanelCreateInput {
  name: string
  type: string
  url?: string
  username?: string
  password?: string
  agent?: string
  status?: 'active' | 'disable'
  namecustom?: string
  methodUsername?: string
  versionPanel?: '0' | '1'
  importSubStatus?: 'onimportsub' | 'offimportsub'
}

/**
 * Create one panel (§D). The server derives the credential shape from the
 * type and writes the initial credential values once inside its INSERT; they
 * are never returned, hinted or logged. Only the fields present are sent.
 */
export async function adminPanelCreate(input: AdminPanelCreateInput): Promise<AdminPanelSummary> {
  const name = guardText(input.name, 100)
  if (!name) fail('Panel name is required.')
  const type = guardText(input.type, 50)
  if (!type) fail('Panel type is required.')
  const payload: Record<string, string> = { name, type }
  const url = guardText(input.url, 2000)
  if (url) payload.url = url
  const username = guardText(input.username, 200)
  if (username) payload.username = username
  // A password/token is a credential: never trimmed, only width-bounded.
  if (typeof input.password === 'string' && input.password !== '') {
    payload.password = input.password.slice(0, 65535)
  }
  if (input.agent !== undefined) {
    // An explicitly chosen representative must never degrade to "all": an
    // empty/blank id is a caller bug, not "no filter".
    const agent = guardText(input.agent, 200)
    if (!agent) fail('Representative id is required.')
    payload.agent = agent
  }
  if (input.status === 'active' || input.status === 'disable') payload.status = input.status
  const namecustom = guardText(input.namecustom, 100)
  if (namecustom) payload.namecustom = namecustom
  const method = guardText(input.methodUsername, 100)
  if (method) payload.method_username = method
  if (input.versionPanel === '0' || input.versionPanel === '1') payload.version_panel = input.versionPanel
  if (input.importSubStatus === 'onimportsub' || input.importSubStatus === 'offimportsub') {
    payload.import_sub_status = input.importSubStatus
  }
  const response = await action<AdminPanelSummary>('admin_panel_create', payload, { method: 'POST' })
  return response.obj
}

/** Non-secret panel settings admin_panel_update accepts, keyed by server field. */
export interface AdminPanelUpdateInput {
  name?: string
  status?: string
  agent?: string
  display_order?: number
  Methodextend?: string
  TestAccount?: string
  limit_panel?: string
  sublink?: string
  config?: string
  conecton?: string
  linksubx?: string
  inboundstatus?: string
  time_usertest?: number
  val_usertest?: number
  status_extend?: string
  subvip?: string
  changeloc?: string
  version_panel?: string
  on_hold_test?: string
  extravol_status?: string
  extratime_status?: string
  import_sub_status?: string
}

const PANEL_UPDATE_TEXT_FIELDS = [
  'status', 'agent', 'Methodextend', 'TestAccount', 'limit_panel', 'sublink', 'config',
  'conecton', 'linksubx', 'inboundstatus', 'status_extend', 'subvip', 'changeloc',
  'version_panel', 'on_hold_test', 'extravol_status', 'extratime_status', 'import_sub_status',
] as const
const PANEL_UPDATE_INT_FIELDS = ['display_order', 'time_usertest', 'val_usertest'] as const

/**
 * Edit one panel's non-secret settings (§D); a rename moves invoice and
 * product locations server-side. Credentials keep their write-only pair.
 */
export async function adminPanelUpdate(
  panelId: unknown,
  input: AdminPanelUpdateInput,
): Promise<AdminPanelDetail> {
  const id = requirePositiveInt(panelId, 'Invalid panel id.')
  const payload: Record<string, string | number> = { panel_id: id }
  if (input.name !== undefined) {
    const name = guardText(input.name, 100)
    if (!name) fail('Panel name is required.')
    payload.name = name
  }
  for (const field of PANEL_UPDATE_TEXT_FIELDS) {
    const value = input[field]
    if (value === undefined) continue
    payload[field] = guardText(value, field === 'linksubx' ? 1000 : 100)
  }
  for (const field of PANEL_UPDATE_INT_FIELDS) {
    const value = input[field]
    if (value === undefined) continue
    if (!Number.isSafeInteger(value) || value < 0) fail('Invalid panel setting.')
    payload[field] = value
  }
  if (Object.keys(payload).length === 1) fail('No panel setting to save.')
  const response = await action<AdminPanelDetail>('admin_panel_update', payload, { method: 'POST' })
  return response.obj
}

/**
 * Delete one panel after echoing its exact name; keyed for replay (§E).
 * The server refuses while any invoice references the panel or when it is
 * the last active one.
 */
export async function adminPanelDelete(
  panelId: unknown,
  confirmName: unknown,
  idempotencyKey?: string,
): Promise<AdminPanelDeleteResult> {
  const id = requirePositiveInt(panelId, 'Invalid panel id.')
  const confirm = guardText(confirmName, 100)
  if (!confirm) fail('Type the panel name to confirm.')
  const response = await action<AdminPanelDeleteResult>(
    'admin_panel_delete',
    {
      panel_id: id,
      confirm_name: confirm,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

/** Clear one panel's stored inbound selection; keyed for replay (§F). */
export async function adminPanelInboundsClear(
  panelName: unknown,
  idempotencyKey?: string,
): Promise<AdminPanelInboundsClearResult> {
  const name = requirePanelName(panelName)
  const response = await action<AdminPanelInboundsClearResult>(
    'admin_panel_inbounds_clear',
    { panel_name: name, idempotency_key: resolveIdempotencyKey(idempotencyKey) },
    { method: 'POST' },
  )
  return response.obj
}

/**
 * Delete one panel through the backup engine (§B) after echoing its exact
 * name; keyed for replay. `forceLive` is the explicit acknowledgement that
 * still-live services are deleted too.
 */
export async function adminPanelBackupDelete(
  panelId: unknown,
  confirmName: unknown,
  forceLive: boolean,
  idempotencyKey?: string,
): Promise<AdminPanelBackupDeleteResult> {
  const id = requirePositiveInt(panelId, 'Invalid panel id.')
  const confirm = guardText(confirmName, 100)
  if (!confirm) fail('Type the panel name to confirm.')
  const response = await action<AdminPanelBackupDeleteResult>(
    'admin_panel_backup_delete',
    {
      panel_id: id,
      confirm_name: confirm,
      force_live: forceLive === true,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

/**
 * Migrate one batch of live services off a panel that is about to be deleted
 * (§C); keyed per batch cursor so a retry of the same batch replays instead of
 * double-migrating. The caller loops while next_cursor is non-empty.
 */
export async function adminPanelMigrateLive(
  panelId: unknown,
  targetCode: unknown,
  confirmName: unknown,
  options: { batchId?: string; nextCursor?: string },
  idempotencyKey?: string,
): Promise<AdminPanelMigrateLiveResult> {
  const id = requirePositiveInt(panelId, 'Invalid panel id.')
  const target = guardText(targetCode, 200)
  const confirm = guardText(confirmName, 100)
  if (target === '' || confirm === '') fail('Invalid migration target.')
  const response = await action<AdminPanelMigrateLiveResult>(
    'admin_panel_migrate_live',
    {
      panel_id: id,
      target_code: target,
      confirm_name: confirm,
      batch_id: guardText(options.batchId ?? '', 32),
      next_cursor: guardText(options.nextCursor ?? '', 200),
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export const GATEWAY_CREDENTIAL_FIELDS = {
  variza: ['variza_api_token', 'variza_webhook_secret'],
} as const
export type GatewayName = keyof typeof GATEWAY_CREDENTIAL_FIELDS
export type GatewayCredentialField = (typeof GATEWAY_CREDENTIAL_FIELDS)[GatewayName][number]
/** PaySetting.ValuePay is TEXT; 4096 is the most the bot's Telegram entry can store. */
export const GATEWAY_CREDENTIAL_MAX = 4096

export async function adminGatewayCredentialsSet(
  gateway: unknown,
  values: Partial<Record<GatewayCredentialField, string>>,
  clears: Partial<Record<GatewayCredentialField, boolean>>,
): Promise<AdminGatewayCredentials> {
  const cleanGateway = guardText(gateway, 50)
  const fields = GATEWAY_CREDENTIAL_FIELDS[cleanGateway as GatewayName]
  if (!cleanGateway || !fields) fail('Unknown gateway.')
  const payload: Record<string, string | boolean> = { gateway_name: cleanGateway }
  for (const field of fields) {
    if (clears[field]) {
      payload[`clear_${field}`] = true
      continue
    }
    const value = values[field]
    if (value === undefined || value.trim() === '') continue
    if (value.trim().startsWith('••••')) fail('Enter a new value, not the masked hint.')
    if (value.length > GATEWAY_CREDENTIAL_MAX) fail('Credential is too long.')
    payload[field] = value
  }
  if (Object.keys(payload).length === 1) fail('No credential to save.')
  const response = await action<AdminGatewayCredentials>(
    'admin_gateway_credentials_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

/** Only the webhook secret is writable: bot_token replacement is a re-provision. */
export const AGENT_CREDENTIAL_WRITE_FIELDS = ['webhook_secret'] as const
export type AgentCredentialField = (typeof AGENT_CREDENTIAL_WRITE_FIELDS)[number]
/** botsaz.webhook_secret is VARCHAR(200). */
export const AGENT_CREDENTIAL_MAX = 200

export async function adminAgentCredentialsSet(
  agentId: unknown,
  values: Partial<Record<AgentCredentialField, string>>,
  clears: Partial<Record<AgentCredentialField, boolean>>,
): Promise<AdminAgentCredentials> {
  const cleanAgentId = guardText(agentId, 200)
  if (!cleanAgentId) fail('Unknown agent.')
  const payload: Record<string, string | boolean> = { agent_id: cleanAgentId }
  for (const field of AGENT_CREDENTIAL_WRITE_FIELDS) {
    if (clears[field]) {
      payload[`clear_${field}`] = true
      continue
    }
    const value = values[field]
    if (value === undefined || value.trim() === '') continue
    if (value.trim().startsWith('••••')) fail('Enter a new value, not the masked hint.')
    if (value.length > AGENT_CREDENTIAL_MAX) fail('Credential is too long.')
    payload[field] = value
  }
  if (Object.keys(payload).length === 1) fail('No credential to save.')
  const response = await action<AdminAgentCredentials>(
    'admin_agent_credentials_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export const KEYBOARD_MAX_ROWS = 13
export const KEYBOARD_MAX_BUTTONS_PER_ROW = 8
export const KEYBOARD_MAX_BUTTONS = 32

export async function adminKeyboardSet(
  rows: unknown,
  lang: string,
): Promise<AdminKeyboardData> {
  if (!Array.isArray(rows) || rows.length === 0 || rows.length > KEYBOARD_MAX_ROWS) {
    fail('Invalid keyboard.')
  }
  const seen = new Set<string>()
  let total = 0
  const clean: string[][] = rows.map((row) => {
    if (!Array.isArray(row) || row.length === 0 || row.length > KEYBOARD_MAX_BUTTONS_PER_ROW) {
      fail('Invalid keyboard row.')
    }
    return row.map((key) => {
      if (typeof key !== 'string' || key === '') fail('Invalid keyboard button.')
      if (seen.has(key)) fail('Duplicate keyboard button.')
      seen.add(key)
      total += 1
      return key
    })
  })
  if (total > KEYBOARD_MAX_BUTTONS) fail('Keyboard is too large.')
  const response = await action<AdminKeyboardData>(
    'admin_keyboard_set',
    { keyboard: clean, lang },
    { method: 'POST' },
  )
  return response.obj
}

export const EXPORT_KINDS = ['payments', 'users', 'invoices', 'summary'] as const

export async function adminExportCreate(
  kind: unknown,
  idempotencyKey?: string,
): Promise<AdminExportResult> {
  const cleanKind = guardText(kind, 20)
  if (!EXPORT_KINDS.includes(cleanKind as (typeof EXPORT_KINDS)[number])) fail('Invalid export kind.')
  const response = await action<AdminExportResult>(
    'admin_export_create',
    {
      kind: cleanKind,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export const CRON_TIME_FIELDS = ['cronvolumere', 'on_hold_day', 'removedayc', 'volumewarn', 'balance_value_alert'] as const
export type CronTimeField = (typeof CRON_TIME_FIELDS)[number]

export async function adminCronFix(): Promise<AdminCronStatus> {
  const response = await action<AdminCronStatus>('admin_cron_fix', {}, { method: 'POST' })
  return response.obj
}

export async function adminCronTimesSet(
  times: Partial<Record<CronTimeField, number>>,
): Promise<AdminCronTimes> {
  const payload: Partial<Record<CronTimeField, number>> = {}
  for (const field of CRON_TIME_FIELDS) {
    const value = times[field]
    if (value === undefined) continue
    payload[field] = requireSettingInt(value, 'Invalid cron time.')
  }
  if (Object.keys(payload).length === 0) fail('No cron time to save.')
  const response = await action<AdminCronTimes>(
    'admin_cron_times_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export async function adminPanelMigrateSingle(
  idInvoice: unknown,
  targetCode: unknown,
  sameServerConfirmed: boolean,
  idempotencyKey?: string,
): Promise<AdminPanelMigrateItem> {
  const id = guardText(idInvoice, 200)
  const target = guardText(targetCode, 200)
  if (id === '' || target === '') fail('Invalid migration target.')
  const response = await action<AdminPanelMigrateItem>(
    'admin_panel_migrate_single',
    {
      id_invoice: id,
      target_code: target,
      same_server_confirmed: sameServerConfirmed === true,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminPanelMigrateBulkDryRun(
  fromCode: unknown,
  toCode: unknown,
  rebuildFromInvoice: boolean,
): Promise<AdminPanelMigrateDryRun> {
  const from = guardText(fromCode, 200)
  const to = guardText(toCode, 200)
  if (from === '' || to === '' || from === to) fail('Invalid migration panels.')
  const response = await action<AdminPanelMigrateDryRun>(
    'admin_panel_migrate_bulk_dry_run',
    { from_code: from, to_code: to, rebuild_from_invoice: rebuildFromInvoice === true },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminPanelMigrateBulkRun(
  fromCode: unknown,
  toCode: unknown,
  options: { nextCursor?: string; batchId?: string; rebuildFromInvoice?: boolean; sameServerConfirmed?: boolean },
  idempotencyKey?: string,
): Promise<AdminPanelMigrateBatch> {
  const from = guardText(fromCode, 200)
  const to = guardText(toCode, 200)
  if (from === '' || to === '' || from === to) fail('Invalid migration panels.')
  const response = await action<AdminPanelMigrateBatch>(
    'admin_panel_migrate_bulk_run',
    {
      from_code: from,
      to_code: to,
      next_cursor: guardText(options.nextCursor ?? '', 200),
      batch_id: guardText(options.batchId ?? '', 32),
      rebuild_from_invoice: options.rebuildFromInvoice === true,
      same_server_confirmed: options.sameServerConfirmed === true,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

export async function adminPanelMigrateBulkRetry(
  batchId: unknown,
  toCode: unknown,
  options: { rebuildFromInvoice?: boolean; sameServerConfirmed?: boolean },
  idempotencyKey?: string,
): Promise<AdminPanelMigrateBatch> {
  const batch = guardText(batchId, 32)
  const to = guardText(toCode, 200)
  if (batch === '' || to === '') fail('Invalid migration retry.')
  const response = await action<AdminPanelMigrateBatch>(
    'admin_panel_migrate_bulk_retry',
    {
      batch_id: batch,
      to_code: to,
      rebuild_from_invoice: options.rebuildFromInvoice === true,
      same_server_confirmed: options.sameServerConfirmed === true,
      idempotency_key: resolveIdempotencyKey(idempotencyKey),
    },
    { method: 'POST' },
  )
  return response.obj
}

/** Name prefix a representative's bot may generate; mirrors the server pattern. */
const AGENT_NAMECUSTOM_PATTERN = /^(?!_)[a-z][a-z\d_]{2,32}(?<!_)$/i

export interface AdminAgentUpdateInput {
  discount?: number
  creditCap?: number
  expireDays?: number
  namecustom?: string
  botPricevolume?: number
  botPricetime?: number
  botMinpricevolume?: number
  botMinpricetime?: number
  hiddenPanels?: string[]
}

/**
 * One representative's user row and sales-bot settings (§B). Only the fields
 * present in the input are sent; the server re-validates every one and returns
 * the changed field names, never the values.
 */
export async function adminAgentUpdate(
  targetUserId: unknown,
  input: AdminAgentUpdateInput,
): Promise<AdminAgentUpdateResult> {
  const target = requireTargetUserId(targetUserId)
  const payload: Record<string, number | string | string[]> = { target_user_id: target }
  if (input.discount !== undefined) {
    payload.discount = requireSettingInt(input.discount, 'Invalid discount.', 100)
  }
  if (input.creditCap !== undefined) {
    payload.credit_cap = requireSettingInt(input.creditCap, 'Invalid credit cap.')
  }
  if (input.expireDays !== undefined) {
    payload.expire_days = requireSettingInt(input.expireDays, 'Invalid expiry.', 36500)
  }
  if (input.namecustom !== undefined) {
    const namecustom = guardText(input.namecustom, 32)
    if (!AGENT_NAMECUSTOM_PATTERN.test(namecustom) || namecustom.toLowerCase() === 'none') {
      fail('Invalid username prefix.')
    }
    payload.namecustom = namecustom
  }
  const botPrices: Array<[keyof AdminAgentUpdateInput, string]> = [
    ['botPricevolume', 'bot_pricevolume'],
    ['botPricetime', 'bot_pricetime'],
    ['botMinpricevolume', 'bot_minpricevolume'],
    ['botMinpricetime', 'bot_minpricetime'],
  ]
  for (const [key, field] of botPrices) {
    const value = input[key]
    if (value !== undefined) payload[field] = requireSettingInt(value, 'Invalid bot price.')
  }
  if (input.hiddenPanels !== undefined) {
    if (!Array.isArray(input.hiddenPanels) || input.hiddenPanels.length > 200) {
      fail('Invalid hidden panels.')
    }
    const seen = new Set<string>()
    for (const panel of input.hiddenPanels) {
      const name = guardText(panel, 100)
      if (name === '') fail('Invalid hidden panels.')
      seen.add(name)
    }
    payload.hidden_panels = [...seen]
  }
  if (Object.keys(payload).length === 1) fail('No setting to save.')
  const response = await action<AdminAgentUpdateResult>(
    'admin_agent_update',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminAgentSaleLimitsInput {
  min?: number
  max?: number
  period?: string
  cap?: number
  floor?: number
}

export const AGENT_SALE_PERIODS = ['none', 'daily', 'monthly'] as const

/** One representative's sale limits (§B); returns the full merged limits object. */
export async function adminAgentSaleLimitsSet(
  targetUserId: unknown,
  input: AdminAgentSaleLimitsInput,
): Promise<AdminAgentSaleLimits> {
  const target = requireTargetUserId(targetUserId)
  const payload: Record<string, number | string> = { target_user_id: target }
  if (input.min !== undefined) payload.min = requireSettingInt(input.min, 'Invalid minimum sale.')
  if (input.max !== undefined) payload.max = requireSettingInt(input.max, 'Invalid maximum sale.')
  if (input.cap !== undefined) payload.cap = requireSettingInt(input.cap, 'Invalid sale cap.')
  if (input.floor !== undefined) payload.floor = requireSettingInt(input.floor, 'Invalid sale floor.')
  if (input.period !== undefined) {
    if (!(AGENT_SALE_PERIODS as readonly string[]).includes(input.period)) {
      fail('Invalid sale period.')
    }
    payload.period = input.period
  }
  if (Object.keys(payload).length === 1) fail('No sale limit to save.')
  const response = await action<AdminAgentSaleLimits>(
    'admin_agent_sale_limits_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminAgentRoleSetOptions {
  /** Required for role 'f': the typed target id, checked server-side too. */
  confirmUserId?: string
}

/** Promote (n/n2) or remove (f) one representative role; keyed for replay. */
export async function adminAgentRoleSet(
  targetUserId: unknown,
  role: 'f' | 'n' | 'n2',
  options: AdminAgentRoleSetOptions = {},
  idempotencyKey?: string,
): Promise<AdminAgentRoleSetResult> {
  const target = requireTargetUserId(targetUserId)
  if (!['f', 'n', 'n2'].includes(role)) fail('Invalid role.')
  const payload: Record<string, string | number> = {
    target_user_id: target,
    role,
    idempotency_key: resolveIdempotencyKey(idempotencyKey),
  }
  if (role === 'f') {
    const confirm = guardText(options.confirmUserId, 20)
    if (confirm !== String(target)) fail('Type the user id to confirm.')
    payload.confirm_user_id = target
  }
  const response = await action<AdminAgentRoleSetResult>(
    'admin_agent_role_set',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

export interface AdminAgentRequestDecideOptions {
  /** Required when approving: the representative role granted to the applicant. */
  type?: 'n' | 'n2'
}

/** Approve or reject one representative request; keyed for replay. */
export async function adminAgentRequestDecide(
  requestId: unknown,
  decision: 'accept' | 'reject',
  options: AdminAgentRequestDecideOptions = {},
  idempotencyKey?: string,
): Promise<AdminAgentRequestDecideResult> {
  const id = guardText(requestId, 20)
  if (!/^\d+$/.test(id)) fail('Invalid request id.')
  if (!['accept', 'reject'].includes(decision)) fail('Invalid decision.')
  const payload: Record<string, string> = {
    request_id: id,
    decision,
    idempotency_key: resolveIdempotencyKey(idempotencyKey),
  }
  if (decision === 'accept') {
    if (options.type !== 'n' && options.type !== 'n2') fail('Choose the representative role.')
    payload.type = options.type
  }
  const response = await action<AdminAgentRequestDecideResult>(
    'admin_agent_request_decide',
    payload,
    { method: 'POST' },
  )
  return response.obj
}

