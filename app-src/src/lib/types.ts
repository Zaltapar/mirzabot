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
}

export interface FeatureStatus {
  toggle_service: boolean
  edit_note: boolean
  report_issue: boolean
  delete_expired: boolean
  delete_service: boolean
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
