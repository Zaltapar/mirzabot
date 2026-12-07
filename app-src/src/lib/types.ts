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
  change_link: boolean
  ticket_status: boolean
  channel_check: boolean
  usertest: boolean
  terms_required: boolean
  terms_accepted: boolean
  test_account_available: boolean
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

export interface RenewResult {
  username: string
  expire: number
  price: number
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
