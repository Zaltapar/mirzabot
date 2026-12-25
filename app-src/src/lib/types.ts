/**
 * Response shapes for api/miniapp.php. Field names mirror the PHP handlers
 * exactly (snake_case, including their quirks) so screens can rely on them.
 */

export interface PaginationMeta {
  currentPage: number
  totalPages: number
  totalItems: number
  limit: number
}

export interface UserInfo {
  codeInvitation: string
  balance: string | number
  phone: string
  count_order: number
  count_payment: number
  group_type: string
  /** Raw role code ('f', 'n', 'n2'); gate features on this, never on group_type. */
  agent?: string
  /** True only for representatives ('n' or 'n2'). */
  is_agent?: boolean
  /** True only for administrators (rule === 'administrator'); gate admin UI on this boolean, never on admin_rule presence. */
  is_admin?: boolean
  admin_rule?: string | null
  time_join: string
  affiliatescount: number | string
}

export interface Country {
  id: string
  name: string
  is_custom: boolean
  is_username: boolean
  is_note: boolean
}

export interface Category {
  id: string | number
  name: string
}

export interface TimeRange {
  id: number
  name: string
  day: number
}

export interface Plan {
  id: string
  name: string
  description: string
  price: string | number
  traffic_gb: string | number
  time_days: number
  category_id: string | number | null
  country_id: string
  time_range_id: string | number
}

export interface CustomPrice {
  price: number | false
  traffic_min: number
  traffic_max: number
  time_min: number
  time_max: number
}

export interface InvoiceSummary {
  id_invoice: string
  username: string
  status: string
  expire: string
  note: string | null
  cached: boolean
  /** Display name for imported URL services (may be empty for panel rows). */
  product_name?: string
  /** True when this invoice came from an accepted URL import. */
  is_imported?: boolean
  /** Resolved panel username for imported URL subscriptions (may be null). */
  real_username?: string | null
  /** Original human label from imported subscription metadata (may be null). */
  display_name?: string | null
  /** Whether exact traffic metadata is available for this imported invoice. */
  traffic_available?: boolean | null
  /** True when the imported subscription has unlimited traffic. */
  unlimited_traffic?: boolean | null
}

export type ServiceConfigType = 'link' | 'config' | 'file' | 'password'

export interface ServiceConfig {
  type: ServiceConfigType
  value: string
  filename?: string
}

export interface ServiceDetail {
  id_invoice: string
  status: string
  username: string
  product_name: string
  total_traffic_gb: number
  used_traffic_gb: number
  remaining_traffic_gb: number
  expiration_time: string
  last_subscription_update: string | null
  online_at: string
  service_output: ServiceConfig[]
  /** Public shop identifier of the panel (marzban_panel.code_panel). */
  panel_id: string
  /** A waiting cancel_service request blocks a second delete of this service. */
  pending_remove_request: boolean
  auto_renew: AutoRenewState
  is_imported?: boolean
  /** Resolved panel username for imported URL subscriptions (may be null). */
  real_username?: string | null
  /** Original human label from imported subscription metadata (may be null). */
  display_name?: string | null
  /** True when imported URL subscription can be renewed via linked panel client. */
  can_renew?: boolean
  /** Whether exact traffic metadata is available. */
  traffic_available?: boolean
  /** True when the imported subscription has unlimited traffic. */
  unlimited_traffic?: boolean
  /** True when cached metadata is available. */
  cached?: boolean
}

export interface FeatureStatus {
  toggle_service: boolean
  edit_note: boolean
  report_issue: boolean
  delete_expired: boolean
  delete_service: boolean
  /** Auto-renew feature flag; the card can still render when the DTO says enabled. */
  auto_renew: boolean
  change_link: boolean
  ticket_status: boolean
  channel_check: boolean
  usertest: boolean
  terms_required: boolean
  terms_accepted: boolean
  test_account_available: boolean
  /** Standalone website (browser mode) master toggle, off by default. */
  browser_login_enabled: boolean
  /** Login Widget bot username (only when browser_login_enabled). */
  bot_username?: string
  /**
   * Telegram OIDC client id for the Login Widget script tag (only when
   * browser_login_enabled; '' when the admin has not configured it).
   */
  browser_oidc_client_id?: string
}

export interface ChannelCheck {
  required: boolean
  joined: boolean
  channels: Array<{ id: string; join: string; remark: string; joined: boolean }>
}

export interface TermsInfo {
  text: string
  required: boolean
  accepted: boolean
}

/** Subscription import availability: the feature flag and the panels that accept imports. */
export interface ImportOptions {
  enabled: boolean
  panels: string[]
}

export interface PaymentHistoryItem {
  id_order: string
  price: string | number
  Payment_Method: string
  payment_Status: string
  time: string
  reconciled: string | number | null
  refunded_at: string | null
}

/**
 * One row of the merged order history: an invoice or a service_other add-on.
 * `status` is normalized server-side (active, unpaid, expired, on_hold,
 * removed, failed, unknown) and `pending` marks an unpaid row.
 */
export interface OrderHistoryItem {
  kind: 'invoice' | 'service'
  id: string
  username: string
  product: string
  price: string | number
  status: string
  time: string
  pending: boolean
}

/** One accumulated page of a history list. */
export interface HistoryPage<T> {
  items: T[]
  meta?: PaginationMeta
}

export interface SupportTicket {
  Tracking: string
  name_departman: string
  text: string
  result: string
  time: string
  status: string
}

/** Payment keys accepted by the wallet_topup handler (note: cart_to_offline). */
export type TopUpMethod = 'cart_to_offline' | 'zarinpal' | 'aqayepardakht' | 'variza'

export interface WalletTopUpResult {
  order_id: string
  method: TopUpMethod
  card_number?: string
  card_name?: string
  receipt_url?: string
  payment_url?: string
}

/**
 * The purchase handler is the one endpoint that does not use the
 * {status,msg,obj} envelope: it returns {success,message,order_id,service}.
 */
export interface PurchaseResult {
  success: true
  message: string
  order_id: string
  service: {
    id: string
    username: string
    status: string
    /** Unix timestamp (seconds); 0 means unlimited. */
    expire: number
  }
}

/**
 * Card-to-card order created from the checkout: the invoice stays unpaid and
 * the payment is linked to it until an admin confirms the receipt.
 */
export interface CardPurchaseResult {
  order_id: string
  invoice_id: string
  card_number: string
  card_name: string
  amount: number
  receipt_url: string
}

/** Live state of one card order, used by the "check status" button. */
export interface CardOrderStatus {
  order_id: string
  invoice_id: string
  price: number
  payment_status: string
  invoice_status: string
  username: string
  delivered: boolean
  refunded: boolean
}

export interface RenewResult {
  username: string
  expire: number
  price: number
  bookkeeping: boolean
  warning?: string
}

/** One add-on (extra volume or extra time) offered for a service. */
export interface ExtraOffer {
  enabled: boolean
  /** Toman per GB (volume) or per day (time), before the account discount. */
  unit_price: number
  min: number
  /** 0 means the panel has no configured maximum. */
  max: number
}

export interface ExtraOptions {
  username: string
  balance: number
  /** Account discount percentage applied at purchase. */
  discount: number
  /** Global sale percentage applied before the account discount. */
  sale: number
  volume: ExtraOffer
  time: ExtraOffer
}

/** Live panel snapshot returned after an extra purchase. */
export interface ExtraServiceSummary {
  username: string
  product_name: string
  status: string
  total_traffic_gb: number
  used_traffic_gb: number
  remaining_traffic_gb: number
  expiration_time: string
}

export interface ExtraPurchaseResult {
  type: 'volume' | 'time'
  amount: number
  unit_price: number
  price: number
  balance: number
  service: ExtraServiceSummary
  bookkeeping: boolean
  warning?: string
}

/** Result objects of the service-management actions in api/miniapp.php. */
export interface ServiceToggleResult {
  status: string
}

export interface EditNoteResult {
  note: string
  panel_synced: boolean
}

export interface ChangeLinkResult {
  subscription_url: string
}

export interface DeleteExpiredResult {
  panel_removed: boolean
}

export interface ReportIssueResult {
  ticket: string
}

export interface TestAccountResult {
  username: string
  subscription_url: string
  configs: unknown[]
}

// ---------------------------------------------------------------------------
// Auto-renew (auto_extend_* actions in api/miniapp.php)
// ---------------------------------------------------------------------------

/** Resolved mode the backend reports for a stored auto-renew spec. */
export type AutoRenewMode = 'product' | 'volume_days'

/** Why a service cannot auto-renew (null when it can). */
export type AutoRenewReason = 'unsupported_type' | 'extend_off' | 'test_service'

/**
 * Explicit allow-list DTO of the service detail and the set/off responses:
 * 17 fields, mirroring mini_auto_renew_dto() exactly.
 */
export interface AutoRenewState {
  /** The deployment's auto_renew feature flag. */
  flag: boolean
  eligible: boolean
  reason: AutoRenewReason | null
  enabled: boolean
  mode: AutoRenewMode | null
  /** True for a custom-volume service; volume/days is offered only then. */
  custom_volume: boolean
  volume_gb: number | null
  days: number | null
  product_id: string | null
  product_name: string | null
  /** Reserved spec price; null when no spec is stored. */
  price: number | null
  renew_at_any_price: boolean
  retries: number
  attempts: number
  last_attempt_at: number
  max_retries: number
  default_retries: number
}

/**
 * Setup-sheet input. `months` is a filter only: the chosen plan sends
 * productId + months and the backend stores the product spec.
 */
export interface AutoRenewSpec {
  mode: AutoRenewMode | 'months'
  volumeGb?: number
  days?: number
  months?: number
  productId?: string
}

/**
 * auto_extend_preview response. Its spec is the response mapping of the
 * stored cron keys, so product_id/product_name/volume_gb/days may be null.
 */
export interface AutoRenewPreview {
  price: number
  balance: number
  sufficient: boolean
  mode: AutoRenewMode
  spec: {
    product_id: string | null
    product_name: string | null
    volume_gb: number | null
    days: number | null
  }
  max_retries: number
  default_retries: number
}

/** auto_extend_set response: the fresh DTO plus the priced/sufficiency line. */
export interface AutoRenewSetResult {
  auto_renew: AutoRenewState
  price: number
  balance: number
  sufficient: boolean
}

// ---------------------------------------------------------------------------
// Representative console (agent_* actions in api/miniapp.php)
// ---------------------------------------------------------------------------

export interface AgentBotInfo {
  username: string
  exists: boolean
  webhook_configured: boolean
  /** Unix timestamp of the sales bot row creation; 0 when unknown. */
  time: number
}

export interface AgentSaleLimits {
  min: number
  max: number
  /** 'daily' | 'monthly' | 'none'. */
  period: string
  cap: number
  current: number
  /** null when no cap is active for the current period. */
  remaining: number | null
}

export interface AgentOverview {
  /** Raw role code; 'n' or 'n2'. */
  agent: string
  is_agent: boolean
  balance: number
  expire: number
  pricediscount: number
  maxbuyagent: number
  namecustom: string
  register: number
  botsaz: AgentBotInfo
  sale_limits: AgentSaleLimits
}

export interface AgentStatsDay {
  /** Gregorian Y-m-d bucket. */
  date: string
  orders: number
  amount: number
}

export interface AgentStats {
  /** 'daily' | 'monthly' | 'none'. */
  period: string
  turnover: number
  orders: number
  active_services: number
  customers: number
  deposits: {
    confirmed_sum: number
    pending_count: number
    pending_sum: number
  }
  /** Last 14 days, oldest first. */
  series: AgentStatsDay[]
}

export interface AgentCustomerItem {
  customer_id: string
  orders: number
  paid_sum: number
  /** Unix timestamp; null when the invoice time is unparseable. */
  last_activity: number | null
}

export interface AgentCustomersPage {
  q: string
  page: number
  limit: number
  total: number
  total_pages: number
  items: AgentCustomerItem[]
}

export interface AgentCustomerInvoice {
  id_invoice: string
  username: string
  status: string
  location: string
  time_sell: string
  note: string
  volume: string
  service_time: string
  price: number
}

export interface AgentCustomerDetail {
  customer_id: string
  /** null when the wallet file is missing or unreadable. */
  balance: number | null
  invoices: AgentCustomerInvoice[]
}

export interface AgentDepositItem {
  id_order: string
  price: number
  payment_Status: string
  time: string
  Payment_Method: string
}

export interface AgentDepositsPage {
  page: number
  limit: number
  total: number
  total_pages: number
  totals: {
    confirmed_sum: number
    pending_count: number
    pending_sum: number
  }
  items: AgentDepositItem[]
}

export interface AgentNaming {
  name: string
  valid: boolean
}

export interface AgentPrices {
  pricevolume: number
  pricetime: number
  minpricevolume: number
  minpricetime: number
}

// ---------------------------------------------------------------------------
// Administrator console (admin_* actions in api/miniapp.php)
// Field-for-field mirrors of the Task 7-14 DTO builders. Ids that are hex
// tokens (id_invoice, id_order) are strings, never numbers. Money and
// counts are numbers. `pages` is 0 when the result set is empty.
// ---------------------------------------------------------------------------

export interface AdminPage<T> {
  items: T[]
  total: number
  page: number
  /** 0 when total is 0 (backend precedent), not 1. */
  pages: number
}

export interface AdminStatsOverview {
  users: number
  orders: number
  revenue: number
  pending_receipts: number
  services_active: number
}

export interface AdminUserSummary {
  id: string
  username: string
  balance: number
  agent: string
  user_status: string
  phone: string
  register: number
}

export interface AdminUserDetail extends AdminUserSummary {
  affiliatescount: number
  limitchangeloc: number
  limit_usertest: number
  cardpayment: boolean
  /** Panel-scoped storage: always null on the read side, never a boolean. */
  hide_panel: null
}

export interface AdminReceiptSummary {
  id_order: string
  id_user: string
  price: number
  status: string
  method: string
  time: string
  id_invoice: string | null
  has_media: boolean
  receipt_type: string | null
  duplicate_of: string | null
  match_type: string | null
  ocr_status: string | null
  ocr_preview: string | null
}

export interface AdminBalanceLogItem {
  time: string
  amount: number
  before: number
  after: number
  source: string
  reason: string | null
  actor_id: string
  ref_id: string | null
}

export type AdminUserPaymentsPage = AdminPage<AdminReceiptSummary>

export type AdminBalanceLogPage = AdminPage<AdminBalanceLogItem>

export interface AdminServiceSummary {
  id_invoice: string
  username: string
  id_user: string
  status: string
  location: string
  product: string
  price: number
  time_sell: string
  note: string
}

/**
 * Read-only auto-renew state on the admin service detail: an explicit
 * allow-list mirror of mini_admin_service_detail_dto() (no panel secrets).
 */
export interface AdminServiceAutoExtend {
  enabled: boolean
  spec: {
    volume_gb: number | null
    days: number | null
    product_id: string
    product_name: string
    price: number | null
    renew_at_any_price: boolean
  }
  retries: number
  attempts: number
  last_attempt_at: number
}

export interface AdminServiceDetail extends AdminServiceSummary {
  volume: string
  service_time: string
  auto_extend: AdminServiceAutoExtend
}

export interface AdminRemoveRequestSummary {
  id_invoice: string
  username: string
  id_user: string
  description: string
  status: string
  /** cancel_service has no time column: always null. */
  time: null
}

/**
 * Result of admin_remove_request_decide (Task 16 mutation). The optional
 * `reason` is a call input to that mutation, not a field of this result
 * or of AdminRemoveRequestSummary.
 */
export interface AdminRemoveRequestDecideResult {
  status: string
  refunded: number
  amount: number
}

// ---------------------------------------------------------------------------
// Phase 2A administrator catalog + support DTO mirrors (Tasks 1-7). Explicit
// allow-lists: ids that are database ints are numbers, string tokens stay
// strings, and resolved names/categories may be null.
// ---------------------------------------------------------------------------

export interface AdminPanelOption {
  name: string
  code: string
  status: string
}

export interface AdminProductSummary {
  id: number
  code: string
  name: string
  price: number
  volume: number
  service_time: number
  location: string
  agent: string
  note: string
  data_limit_reset: string
  category: string | null
  status: string
  one_buy: boolean
  limit_ip: number
  display_order: number
}

export interface AdminProductsPage extends AdminPage<AdminProductSummary> {
  panels: AdminPanelOption[]
  categories: AdminCategorySummary[]
}

export interface AdminProductDetail {
  product: AdminProductSummary
  count_invoice: number
  sum_invoice: number
}

export interface AdminCategorySummary {
  id: number
  remark: string
  display_order: number
}

export type AdminCategoryPage = AdminPage<AdminCategorySummary>

export interface AdminGiftCode {
  id: number
  code: string
  price: number
  limit_use: number
  limit_used: number
}

export type AdminGiftCodePage = AdminPage<AdminGiftCode>

export interface AdminDiscount {
  id: number
  code: string
  percent: number
  limit: number
  used: number
  agent: string
  use_first: string
  use_user: string
  product_code: string
  product_name: string | null
  panel_code: string
  panel_name: string | null
  time: string
  type: string
}

export type AdminDiscountPage = AdminPage<AdminDiscount>

export interface AdminTicketSummary {
  id: number
  tracking: string
  id_user: string
  username: string
  department: string
  text: string
  result: string
  time: string
  status: string
}

export type AdminTicketPage = AdminPage<AdminTicketSummary>

export type AdminMiniappFeatureKey = 'toggle_service' | 'edit_note' | 'report_issue' | 'delete_expired' | 'change_link' | 'ticket_status' | 'channel_check' | 'usertest' | 'delete_service' | 'auto_renew'
export type AdminFeatureSwitchKey = 'statusbot' | 'role' | 'notifnew' | 'usernamebtn' | 'inlinebtnmain' | 'modern_buttons' | 'rich_messages' | 'keyconfig' | 'statussupportpv' | 'btn_status_category' | 'linkappstatus' | 'Authenticationphone' | 'Authenticationiran' | 'verifystart' | 'verifybyuser' | 'bulkbuy' | 'compycart' | 'cardprotect' | 'Debtsettlement' | 'alert_balance' | 'changeloc' | 'statusnamecustom' | 'statusnamecustomf' | 'customtime_zero_approval' | 'ocr_enabled'
export type AdminCronFeatureKey = 'test' | 'day' | 'volume' | 'remove' | 'remove_volume' | 'on_hold' | 'autoextend' | 'uptime_node' | 'uptime_panel'
export type AdminSettingsGroup = 'miniapp_features' | 'feature_switch' | 'cron_feature'
export interface AdminSettings { miniapp_features: Record<AdminMiniappFeatureKey, boolean>; feature_switches: Record<AdminFeatureSwitchKey, boolean>; cron_features: Record<AdminCronFeatureKey, boolean> }
export type AdminBotTextLang = 'fa' | 'en' | 'ru' | 'zh'
export interface AdminBotTextLanguage { code: AdminBotTextLang; label: string }
export interface AdminBotTextItem { key: string; label: string; default: string; value: string; overridden: boolean }
export interface AdminBotTextsData { lang: AdminBotTextLang; langs: AdminBotTextLanguage[]; items: AdminBotTextItem[] }
export interface AdminArticle { id: number; name: string; category: string; type_media: string; media: string; description: string }
export type AdminArticlePage = AdminPage<AdminArticle>
export interface AdminAppButton { id: number; name: string; link: string }
export type AdminAppButtonPage = AdminPage<AdminAppButton>
export interface AdminChannel { remark: string; link: string; linkjoin: string }
export interface AdminChannelsData { items: AdminChannel[]; report_channel: string }
export type AdminAccountRule = 'administrator' | 'Seller' | 'support'
export interface AdminAccount { id_admin: string; rule: string; is_self: boolean }
export interface AdminAccountsData { items: AdminAccount[] }
export type AdminShopSettingKey = 'globalsale' | 'globalsale_percent' | 'discount_code_entry' | 'extra_volume' | 'direct_buy' | 'time_extra' | 'disorder_report' | 'general_category' | 'category_time' | 'change_service_status' | 'show_price' | 'show_config' | 'refund_button'
export interface AdminShopSettings { globalsale: boolean; globalsale_percent: number; discount_code_entry: boolean; extra_volume: boolean; direct_buy: boolean; time_extra: boolean; disorder_report: boolean; general_category: boolean; category_time: boolean; change_service_status: boolean; show_price: boolean; show_config: boolean; refund_button: boolean }
export type AdminDepositRole = 'f' | 'n' | 'n2' | 'allusers'
export interface AdminDepositLimitGroup { f: number; n: number; n2: number; allusers: number }
export type AdminDepositLimitKey = 'daily_limit' | 'wallet_limit' | 'balance_min' | 'balance_max'
export interface AdminDepositSettings { autoconfirm_cart: boolean; autoconfirm_max: number; autoconfirm_minutes: number; excluded_user_ids: string[]; daily_limit: AdminDepositLimitGroup; wallet_limit: AdminDepositLimitGroup; balance_min: AdminDepositLimitGroup; balance_max: AdminDepositLimitGroup }
export interface AdminCard { ref: string; hint: string; namecard: string }
export type AdminCardRole = 'f' | 'n' | 'n2' | 'allusers'
export interface AdminCardLimitGroup { f: number; n: number; n2: number; allusers: number }
export type AdminCardSettingKey = 'support_username' | 'support_id' | 'offline_pv' | 'card_min' | 'card_max'
export interface AdminCardSettings { cards: AdminCard[]; support_username: string; support_id: string; offline_pv: boolean; showcard: boolean; card_min: AdminCardLimitGroup; card_max: number }
export type AdminCardVisibilityScope = 'all' | 'non_agents' | 'setting_only'
export interface AdminCardShowcardResult { showcard: boolean; scope: AdminCardVisibilityScope }
export interface AdminUserCardVisibilityResult { cardpayment: boolean }
export interface AdminUserCardBatchResult { updated: string[]; skipped: string[] }
export interface AdminTestLimits { default_limit: number }
export interface AdminChangeLocationLimits { free: number; all: number }
export interface AdminUserTestLimitResult { limit: number }
export interface AdminLocationResetResult { reset: boolean }
export type AdminRewardsSettingKey = 'lottery_enabled' | 'lottery_agent_enabled' | 'lottery_prize_one' | 'lottery_prize_two' | 'lottery_prize_three' | 'wheel_first_purchase_enabled' | 'wheel_agent_enabled' | 'wheel_dice_enabled' | 'wheel_prize' | 'affiliate_commission_enabled' | 'affiliate_first_buy_enabled' | 'affiliate_start_gift_enabled' | 'affiliate_commission_percent' | 'affiliate_start_gift_amount' | 'affiliate_referral_enabled' | 'affiliate_referral_threshold' | 'affiliate_referral_volume' | 'affiliate_referral_time' | 'affiliate_banner_media' | 'affiliate_banner_text'
export interface AdminRewardsSettings { lottery_enabled: boolean; lottery_agent_enabled: boolean; lottery_prize_one: number; lottery_prize_two: number; lottery_prize_three: number; wheel_first_purchase_enabled: boolean; wheel_agent_enabled: boolean; wheel_dice_enabled: boolean; wheel_prize: number; affiliate_commission_enabled: boolean; affiliate_first_buy_enabled: boolean; affiliate_start_gift_enabled: boolean; affiliate_commission_percent: number; affiliate_start_gift_amount: number; affiliate_referral_enabled: boolean; affiliate_referral_threshold: number; affiliate_referral_volume: number; affiliate_referral_time: number; affiliate_banner_media: string; affiliate_banner_text: string }

export interface AdminSmartRuleSummary { id: number; title: string; segment: string; segment_param: number; frequency: string; active: boolean; last_run: number; last_count: number }
export interface AdminSmartRuleDetail extends AdminSmartRuleSummary { message: string; button: string; targets: number; sent_recent: number; sent_total: number }
export interface AdminSmartRulesData { items: AdminSmartRuleSummary[] }
export interface AdminDepartment { id: number; idsupport: string; name: string }
export interface AdminDepartmentsData { items: AdminDepartment[] }
export interface AdminSmartRuleRunResult { queued: number }
export interface AdminSmartRuleDeleteResult { deleted: boolean }
export interface AdminDepartmentDeleteResult { deleted: boolean }

export interface AdminBroadcastPanel { code: string; name: string }
export interface AdminBroadcastMeta { types: string[]; audiences: string[]; agents: string[]; buttons: string[]; panels: AdminBroadcastPanel[]; max_message_length: number; max_days: number }
export interface AdminBroadcastStatus { manual_active: boolean; manual_type: string; manual_remaining: number; smart_active: boolean; smart_rule_id: number; smart_remaining: number }
export interface AdminBroadcastPreview { count: number }
export interface AdminBroadcastSendResult { queued: number }
export interface AdminBroadcastCancelResult { cancelled: boolean }
export interface AdminSmartCancelResult { cancelled: boolean }
export interface AdminMassBalanceCounts { all: number; customer: number; notcustomer: number }
export interface AdminMassBalanceMeta { agents: string[]; customer_types: string[]; counts: Record<string, AdminMassBalanceCounts> }
export interface AdminMassBalanceResult { affected: number; amount: number; agent: string; customer_type: string; notified: boolean }
export interface AdminChannelExemptResult { joinchannel: string; changed: boolean }
export interface AdminReceiptDeleteResult { receipt_id: string; deleted: boolean }
export interface AdminImportRequest { id: number; user_id: string; username: string; panel_name: string; sub_username: string; sub_url: string; remaining_traffic: string; remaining_days: string; created_at: number }
export interface AdminImportRequestsData { items: AdminImportRequest[]; count: number }
export interface AdminImportDecideResult { import_id: number; decision: 'approve' | 'deny'; status: 'approved' | 'denied' }
export interface AdminManualConfigPanel { name: string; code: string; status: string }
export interface AdminManualConfigProduct { code: string; name: string }
export interface AdminManualConfigItem { id: number; name: string; product_code: string; status: string; sold: boolean }
export interface AdminManualConfigsData { panels: AdminManualConfigPanel[]; panel_name: string; items: AdminManualConfigItem[]; products: AdminManualConfigProduct[]; total: number; page: number; pages: number }
export interface AdminManualConfigAddResult { inserted: number }
export interface AdminManualConfigDeleteResult { deleted: boolean }
export interface AdminManualConfigUpdateResult { updated: boolean }
export interface AdminManualOrderUser { id: string; username: string; balance: number }
export interface AdminManualOrderPanel { name: string; code: string; status: string; type: string }
export interface AdminManualOrderProduct { id: number; code: string; name: string; price: number; volume: number; service_time: number }
export interface AdminManualOrderMeta { user: AdminManualOrderUser | null; panels: AdminManualOrderPanel[]; panel_name: string; products: AdminManualOrderProduct[]; price: number | null; can_pay: boolean | null }
export interface AdminManualOrderResult { username: string; mode: 'pay' | 'free'; price: number; charged: number; balance_after: number }
export type AdminUserTransferTableKey = 'payment_report' | 'invoice' | 'support_message' | 'service_other' | 'giftcode_consumed' | 'cancel_service' | 'import_request' | 'wheel_list' | 'balance_log' | 'botsaz' | 'message_rule_sent' | 'user_action_stats' | 'reagent_report'
export interface AdminUserTransferAccount { id: string; username: string; balance: number; agent: string; user_status: string; register: number; affiliatescount: number; invoices: number; active_invoices: number; panels: string[]; botsaz: boolean }
export interface AdminUserTransferCount { from: number; to: number }
export type AdminUserTransferCounts = Record<AdminUserTransferTableKey, AdminUserTransferCount>
export type AdminUserTransferMoved = Record<AdminUserTransferTableKey, number>
export interface AdminUserTransferPreview { from: AdminUserTransferAccount; to: AdminUserTransferAccount; counts: AdminUserTransferCounts; blockers: string[]; warnings: string[]; plan: string; can_transfer: boolean }
export interface AdminUserTransferResult { from_user_id: string; to_user_id: string; balance_moved: number; balance_after: number; moved: AdminUserTransferMoved }

/** One panel row: the id addresses detail/update/delete, credentials stay masked. */
export interface AdminPanelSummary { id: number; name: string; code: string; type: string; agent: string; status: string; method_username: string; namecustom: string }
export interface AdminPanelsData { items: AdminPanelSummary[]; methods: string[]; namecustom_methods: string[]; panel_types: string[] }
export interface AdminCredentialField {
  configured: boolean
  hint: string
}
export interface AdminPanelCredentialFields {
  url_panel: AdminCredentialField
  username_panel: AdminCredentialField
  password_panel: AdminCredentialField
  secret_code: AdminCredentialField
}
export interface AdminPanelCredentials {
  panel_name: string
  fields: AdminPanelCredentialFields
}
/**
 * Detail DTO returned by admin_panel_update (§D): the summary plus the
 * operational fields, masked credentials, read-only prices and inbound
 * counters. Secret values never appear here.
 */
export interface AdminPanelDetail extends AdminPanelSummary {
  display_order: number
  sublink: string
  config: string
  conecton: string
  TestAccount: string
  limit_panel: string
  Methodextend: string
  status_extend: string
  subvip: string
  changeloc: string
  version_panel: string
  on_hold_test: string
  import_sub_status: string
  extravol_status: string
  extratime_status: string
  time_usertest: string
  val_usertest: string
  inboundstatus: string
  linksubx_configured: boolean
  credentials: AdminPanelCredentialFields
  prices: Record<string, number | string | null>
  inbounds: { stored_count: number }
  proxies_configured: boolean
}
/** Stored inbound selection plus the live Marzban catalogue (§F). */
export interface AdminPanelInbounds {
  panel_name: string
  type: string
  inbounds: unknown[] | null
  live_supported: boolean
  available: Array<{ protocol: string; tag: string }> | null
}
export interface AdminPanelDeleteResult { deleted: boolean; products_disabled: number }
/** Delete preflight for one panel (§A): counts, guards, reachability and the local pair matrix. Credentials never appear. */
export interface AdminPanelDeleteOptionsPanel { id: number; name: string; type: string; status: string }
export interface AdminPanelDeleteOptionsTarget { code: string; name: string; type: string; pair_ok: boolean; reason: string }
export interface AdminPanelDeleteOptions {
  panel: AdminPanelDeleteOptionsPanel
  invoices: number
  live_by_time: number
  reachable: boolean
  traffic_unknown: boolean
  pending_payments: number
  busy: number
  last_active_guard: boolean
  backup_writable: boolean
  migrate: { enabled: boolean; targets: AdminPanelDeleteOptionsTarget[] }
}
/** Backed-up delete outcome (§B): a bare backup file name, never an absolute path. */
export interface AdminPanelBackupDeleteCounts { invoices: number; service_other: number; hidden_botsaz: number; hidden_product: number; products_disabled: number; payments_kept: number }
export interface AdminPanelBackupDeleteResult { deleted: boolean; backup_file: string; manifest_file: string; counts: AdminPanelBackupDeleteCounts; live_forced: boolean }
/** One live-migration batch (§C); items carry the engine's own phase/reason. */
export interface AdminPanelMigrateLiveResult {
  batch_id: string
  next_cursor: string
  batch_size: number
  processed: number
  migrated: number
  skipped: number
  failed: number
  remaining: number
  reachable: boolean
  code: string
  items: AdminPanelMigrateItem[]
}
export interface AdminPanelInboundsClearResult { cleared: boolean }
export interface AdminGatewayCredentials {
  gateway: string
  fields: Record<string, AdminCredentialField>
}
export interface AdminAgentCredentialItem {
  agent_id: string
  bot_username: string
  fields: Record<string, AdminCredentialField>
}
export interface AdminAgentCredentials {
  items: AdminAgentCredentialItem[]
}
export interface AdminAgentBot {
  exists: boolean
  username: string
  webhook_configured: boolean
}
export interface AdminAgentAffiliates {
  referrer_id: string | null
  count: number
}
/** M13 allow-list of one representative row (mini_admin_agent_summary). */
export interface AdminAgentSummary {
  user_id: string
  username: string
  role: string
  user_status: string
  balance: number
  discount: number
  credit_cap: number
  expire: number | null
  register: number
  namecustom: string
  bot: AdminAgentBot
  affiliates: AdminAgentAffiliates
}
export interface AdminAgentSaleLimits {
  min: number
  max: number
  period: string
  cap: number
  floor: number
  current: number
  remaining: number | null
}
export interface AdminAgentBotPrices {
  pricevolume: number
  pricetime: number
  minpricevolume: number
  minpricetime: number
}
export interface AdminAgentBotSettings {
  exists: boolean
  username: string
  webhook_configured: boolean
  prices: AdminAgentBotPrices
  hidden_panels: string[]
}
/** One representative approval-queue item (admin_agent_requests_list). */
export interface AdminAgentRequest {
  id: string
  username: string
  time: string
  description: string
  status: string
  type: string
}
/** The detail DTO's own request card omits the queue-only username field. */
export interface AdminAgentDetailRequest extends Omit<AdminAgentRequest, 'username'> {}
export interface AdminAgentDetail extends AdminAgentSummary {
  sale_limits: AdminAgentSaleLimits
  bot_settings: AdminAgentBotSettings
  request: AdminAgentDetailRequest | null
  login_codes: { active: number }
  stats: { customers: number; orders: number; paid_sum: number }
}
export interface AdminAgentStats {
  total: number
  normal: number
  senior: number
  pending_requests: number
  total_balance: number
}
export interface AdminAgentPage {
  page: number
  limit: number
  total: number
  total_pages: number
  global_floor: number
  stats: AdminAgentStats
  items: AdminAgentSummary[]
}
export interface AdminAgentRequestsPage {
  page: number
  limit: number
  total: number
  total_pages: number
  items: AdminAgentRequest[]
}
export interface AdminAgentUpdateResult { changed: string[] }
export interface AdminAgentRoleSetResult {
  role: string
  changed: boolean
  request_reviewed?: boolean
  reset?: string[]
  bot_exists?: boolean
}
export interface AdminAgentRequestDecideResult {
  decision: 'accept' | 'reject'
  type?: string
  refunded?: number
}
export interface AdminExportResult { sent: boolean; kind: string; rows: number }

export interface AdminKeyboardCatalogItem {
  key: string
  label: string
}

export interface AdminKeyboardLimits {
  max_rows: number
  max_buttons_per_row: number
  max_buttons: number
  max_json_bytes: number
}

export interface AdminKeyboardData {
  rows: string[][]
  legacy: string[]
  catalog: AdminKeyboardCatalogItem[]
  defaults: string[][]
  limits: AdminKeyboardLimits
  valid: boolean
  inline_mode: boolean
}

export interface AdminCronJob {
  job: string
  title: string
  schedule: string
  interval_minutes: number
  last_run: number | null
  ago_seconds: number | null
  failed: boolean
  state: 'ok' | 'stale' | 'never' | 'error' | 'disabled'
}
export interface AdminCronTimes {
  cronvolumere: number
  on_hold_day: number
  removedayc: number
  volumewarn: number
  balance_value_alert: number
}
export interface AdminCronStatus {
  dispatcher: { last_run: number | null; running: boolean; ago_seconds: number | null }
  jobs: AdminCronJob[]
  runtime: { php_cli: string | null; pdo_mysql: boolean | null }
  command: string | null
  times: AdminCronTimes
}

export interface AdminPanelMigratePanel {
  name: string
  code: string
  type: string
  status: string
}

export interface AdminPanelMigrateStatus {
  enabled: boolean
  batch_size: number
  panels: AdminPanelMigratePanel[]
}

export interface AdminPanelMigrateItem {
  id_invoice: string
  phase: string
  reason: string
  ok: boolean
  source_removed: boolean
}

export interface AdminPanelMigrateBatch {
  batch_id: string
  next_cursor: string
  batch_size: number
  processed: number
  done: number
  failed: number
  auto_rebuild: number
  results: AdminPanelMigrateItem[]
}

export interface AdminPanelMigrateDryRun {
  eligible: number
  blocked_incompatible: number
  blocked_status: number
  source_unreachable: number
  duplicate_on_target: number
  items_total: number
  items: { id_invoice: string; username: string; reason: string }[]
}

export interface AdminAdvancedGateway {
  gateway: string
  label: string
  enabled: boolean
  min: number
  max: number
  cashback: number | null
}

export interface AdminAdvancedSettings {
  browser: {
    enabled: boolean
    bot_username: string
    oidc_client_id: string
    oidc_client_secret: { configured: boolean; hint: string }
  }
  runtime: {
    payg_enabled: boolean
    cleanup_enabled: boolean
    cleanup_days: number
    cleanup_notify: boolean
    owner_inactive_days: number
    card_protect_content: boolean
    import_sub_enabled: boolean
    import_menu_button: boolean
  }
  security: { allowed_ips: string }
  gateways: AdminAdvancedGateway[]
}

export type AdminAdvancedSettingsGroup = 'browser' | 'runtime' | 'security_ips' | 'security_password' | 'gateway'

export interface AdminAdvancedSettingsSetResult {
  group: AdminAdvancedSettingsGroup
  changed: string[]
  keyboard_updated?: boolean
  markers_reset?: number
}
