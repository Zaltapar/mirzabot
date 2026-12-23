import { useInfiniteQuery, useQuery } from '@tanstack/react-query'

import { action, actionBlob, type ActionParams } from './api'
import { autoRenewSpecParams } from './service-actions'
import type {
  AdminAccountsData,
  AdminAdvancedSettings,
  AdminAgentCredentials,
  AdminAgentDetail,
  AdminAgentPage,
  AdminAgentRequestsPage,
  AdminAppButtonPage,
  AdminArticle,
  AdminArticlePage,
  AdminBalanceLogPage,
  AdminBotTextsData,
  AdminBroadcastMeta,
  AdminBroadcastStatus,
  AdminCardSettings,
  AdminCategoryPage,
  AdminChangeLocationLimits,
  AdminChannelsData,
  AdminCronStatus,
  AdminDepartmentsData,
  AdminDepositSettings,
  AdminDiscount,
  AdminDiscountPage,
  AdminGatewayCredentials,
  AdminGiftCode,
  AdminGiftCodePage,
  AdminImportRequestsData,
  AdminKeyboardData,
  AdminManualConfigsData,
  AdminManualOrderMeta,
  AdminMassBalanceMeta,
  AdminPage,
  AdminPanelCredentials,
  AdminPanelDeleteOptions,
  AdminPanelDetail,
  AdminPanelInbounds,
  AdminPanelMigrateStatus,
  AdminPanelsData,
  AdminProductDetail,
  AdminProductsPage,
  AdminReceiptSummary,
  AdminRemoveRequestSummary,
  AdminRewardsSettings,
  AdminServiceDetail,
  AdminServiceSummary,
  AdminSettings,
  AdminShopSettings,
  AdminSmartRuleDetail,
  AdminSmartRulesData,
  AdminStatsOverview,
  AdminTestLimits,
  AdminTicketPage,
  AdminTicketSummary,
  AdminUserDetail,
  AdminUserPaymentsPage,
  AdminUserSummary,
  AdminUserTransferPreview,
  AgentCustomerDetail,
  AgentCustomersPage,
  AgentDepositsPage,
  AgentNaming,
  AgentOverview,
  AgentPrices,
  AgentStats,
  AutoRenewPreview,
  AutoRenewSpec,
  Category,
  ChannelCheck,
  Country,
  CustomPrice,
  ExtraOptions,
  FeatureStatus,
  HistoryPage,
  ImportOptions,
  InvoiceSummary,
  OrderHistoryItem,
  PaginationMeta,
  PaymentHistoryItem,
  Plan,
  ServiceDetail,
  SupportTicket,
  TermsInfo,
  TimeRange,
  UserInfo,
} from './types'

export const queryKeys = {
  userInfo: ['user_info'] as const,
  invoices: (page: number, query: string) => ['invoices', page, query] as const,
  invoicesInfinite: (query: string) => ['invoices', 'infinite', query] as const,
  featureStatus: ['feature_status'] as const,
  countries: ['countries'] as const,
  service: (username: string) => ['service', username] as const,
  autoRenewPreview: (username: string, idInvoice: string, spec: string) =>
    ['auto_renew_preview', username, idInvoice, spec] as const,
  extraOptions: (username: string) => ['extra_options', username] as const,
  categories: (countryId: string) => ['categories', countryId] as const,
  timeRanges: (countryId: string) => ['time_ranges', countryId] as const,
  plans: (countryId: string, categoryId: string, durationDay: number) =>
    ['plans', countryId, categoryId, durationDay] as const,
  customPrice: (countryId: string, trafficGb: number, timeDays: number) =>
    ['custom_price', countryId, trafficGb, timeDays] as const,
  paymentHistory: ['payment_history'] as const,
  paymentHistoryInfinite: (status: string) => ['payment_history', 'infinite', status] as const,
  orderHistoryInfinite: (status: string) => ['order_history', 'infinite', status] as const,
  terms: ['terms'] as const,
  channelCheck: ['channel_check'] as const,
  importOptions: ['import-options'] as const,
  tickets: ['tickets'] as const,
  agentOverview: ['agent', 'overview'] as const,
  agentStats: ['agent', 'stats'] as const,
  agentCustomersInfinite: (query: string) => ['agent', 'customers', 'infinite', query] as const,
  agentCustomer: (customerId: string) => ['agent', 'customer', customerId] as const,
  agentDepositsInfinite: ['agent', 'deposits', 'infinite'] as const,
  agentNaming: ['agent', 'naming'] as const,
  agentPrices: ['agent', 'prices'] as const,
  adminStats: ['admin', 'stats'] as const,
  adminUsers: (params: AdminUsersParams) => ['admin', 'users', params] as const,
  adminUserDetail: (targetUserId: string) => ['admin', 'user', targetUserId] as const,
  adminUserPayments: (targetUserId: string, page: number, limit: number) =>
    ['admin', 'user-payments', targetUserId, page, limit] as const,
  adminUserBalanceLog: (targetUserId: string, page: number, limit: number) =>
    ['admin', 'user-balance-log', targetUserId, page, limit] as const,
  adminServices: (q: string, status: string, page: number, limit: number) =>
    ['admin', 'services', q, status, page, limit] as const,
  adminServiceDetail: (idInvoice: string) => ['admin', 'service', idInvoice] as const,
  adminReceipts: (page: number, limit: number, status: string = '') => ['admin', 'receipts', status, page, limit] as const,
  adminReceiptMedia: (receiptId: string) => ['admin', 'receipt-media', receiptId] as const,
  adminRemoveRequests: (page: number, limit: number) =>
    ['admin', 'remove-requests', page, limit] as const,
  adminProducts: (q: string, category: string, panelName: string, agent: string, page: number, limit: number) =>
    ['admin', 'products', q, category, panelName, agent, page, limit] as const,
  adminProductDetail: (productId: number) => ['admin', 'product', productId] as const,
  adminCategories: (q: string, page: number, limit: number) =>
    ['admin', 'categories', q, page, limit] as const,
  adminGiftCodes: (q: string, page: number, limit: number) =>
    ['admin', 'giftcodes', q, page, limit] as const,
  adminGiftCodeDetail: (giftcodeId: number) => ['admin', 'giftcode', giftcodeId] as const,
  adminDiscounts: (q: string, page: number, limit: number) =>
    ['admin', 'discounts', q, page, limit] as const,
  adminDiscountDetail: (discountId: number) => ['admin', 'discount', discountId] as const,
  adminTickets: (q: string, status: string, page: number, limit: number) =>
    ['admin', 'tickets', q, status, page, limit] as const,
  adminTicketDetail: (tracking: string) => ['admin', 'ticket', tracking] as const,
  adminSettings: () => ['admin', 'settings'] as const,
  adminAdvancedSettings: ['admin', 'advanced-settings'] as const,
  adminBotTexts: (lang: string, q: string) => ['admin', 'bot-texts', lang, q] as const,
  adminArticles: (q: string, category: string, page: number, limit: number) => ['admin', 'articles', q, category, page, limit] as const,
  adminArticleDetail: (articleId: number) => ['admin', 'article', articleId] as const,
  adminAppButtons: (q: string, page: number, limit: number) => ['admin', 'app-buttons', q, page, limit] as const,
  adminChannels: () => ['admin', 'channels'] as const,
  adminAccounts: () => ['admin', 'accounts'] as const,
  adminShopSettings: () => ['admin', 'shop-settings'] as const,
  adminDepositSettings: () => ['admin', 'deposit-settings'] as const,
  adminCardSettings: () => ['admin', 'card-settings'] as const,
  adminTestLimits: () => ['admin', 'test-limits'] as const,
  adminChangeLocationLimits: () => ['admin', 'change-location-limits'] as const,
  adminRewardsSettings: () => ['admin', 'rewards-settings'] as const,
  adminSmartRules: () => ['admin', 'smart-rules'] as const,
  adminSmartRuleDetail: (ruleId: number) => ['admin', 'smart-rule', ruleId] as const,
  adminDepartments: () => ['admin', 'departments'] as const,
  adminBroadcastMeta: () => ['admin', 'broadcast-meta'] as const,
  adminBroadcastStatus: () => ['admin', 'broadcast-status'] as const,
  adminMassBalanceMeta: () => ['admin', 'mass-balance-meta'] as const,
  adminImportRequests: () => ['admin', 'import-requests'] as const,
  adminManualConfigs: (panelName: string, page: number) => ['admin', 'manual-configs', panelName, page] as const,
  adminManualOrderMeta: (targetUserId: number, panelName: string, productId: number) => ['admin', 'manual-order-meta', targetUserId, panelName, productId] as const,
  adminUserTransferPreview: (fromUserId: string, toUserId: string) => ['admin', 'user-transfer-preview', fromUserId, toUserId] as const,
  adminPanels: () => ['admin', 'panels'] as const,
  adminPanelCredentials: (panelName: string) => ['admin', 'panel-credentials', panelName] as const,
  adminPanelDetail: (panelId: number) => ['admin', 'panel', panelId] as const,
  adminPanelInbounds: (panelName: string) => ['admin', 'panel-inbounds', panelName] as const,
  adminPanelDeleteOptions: (panelId: number) => ['admin', 'panel-delete-options', panelId] as const,
  adminGatewayCredentials: (gateway: string) => ['admin', 'gateway-credentials', gateway] as const,
  adminAgentCredentials: () => ['admin', 'agent-credentials'] as const,
  adminAgents: (filters: AdminAgentsFilters) => ['admin', 'agents', filters] as const,
  adminAgent: (id: string) => ['admin', 'agent', id] as const,
  adminAgentRequests: (status: string) => ['admin', 'agent-requests', status] as const,
  adminKeyboard: (lang: string) => ['admin', 'keyboard', lang] as const,
  adminCronStatus: () => ['admin', 'cron-status'] as const,
  adminPanelMigrateStatus: () => ['admin', 'panel-migrate', 'status'] as const,
}

export interface InvoicesData {
  invoices: InvoiceSummary[]
  meta?: PaginationMeta
}

export function useUserInfo(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.userInfo,
    queryFn: async () => (await action<UserInfo>('user_info')).obj,
    enabled,
    staleTime: 60_000,
  })
}

/** Wallet/feature flags: what the mini app may offer this user right now. */
export function useFeatureStatus(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.featureStatus,
    queryFn: async () => (await action<FeatureStatus>('feature_status')).obj,
    enabled,
    staleTime: 60_000,
  })
}

/** Subscription import availability and the panels that accept imports. */
export function useImportOptions(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.importOptions,
    queryFn: async () => (await action<ImportOptions>('import_options', {}, { method: 'GET' })).obj,
    enabled,
    staleTime: 60_000,
  })
}

export function useInvoices(enabled: boolean, page = 1, search = '') {
  return useQuery({
    queryKey: queryKeys.invoices(page, search),
    queryFn: async (): Promise<InvoicesData> => {
      const response = await action<InvoiceSummary[]>('invoices', {
        page,
        limit: 10,
        q: search || undefined,
      })
      return { invoices: response.obj ?? [], meta: response.meta }
    },
    enabled,
    staleTime: 30_000,
  })
}

/**
 * Paginated service list for the services screen: pages accumulate in the
 * cache, but the screen only fetches the next page when "Load more" is tapped
 * (deliberately not an infinite scroll).
 */
export function useInvoicesInfinite(enabled: boolean, search = '') {
  return useInfiniteQuery({
    queryKey: queryKeys.invoicesInfinite(search),
    queryFn: async ({ pageParam }): Promise<InvoicesData> => {
      const response = await action<InvoiceSummary[]>('invoices', {
        page: pageParam,
        limit: 10,
        q: search || undefined,
      })
      return { invoices: response.obj ?? [], meta: response.meta }
    },
    initialPageParam: 1,
    getNextPageParam: (lastPage) => {
      const meta = lastPage.meta
      if (!meta) return undefined
      return meta.currentPage < meta.totalPages ? meta.currentPage + 1 : undefined
    },
    enabled,
    staleTime: 30_000,
  })
}

/** Wallet payments, newest first (the handler returns the last 20). */
export function usePaymentHistory(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.paymentHistory,
    queryFn: async () => (await action<PaymentHistoryItem[]>('payment_history')).obj ?? [],
    enabled,
    staleTime: 15_000,
  })
}

/** Shared "Load more" pagination for the two history endpoints. */
function historyNextPage(lastPage: HistoryPage<unknown> | undefined): number | undefined {
  const meta = lastPage?.meta
  if (!meta) return undefined
  return meta.currentPage < meta.totalPages ? meta.currentPage + 1 : undefined
}

/** Full order history (invoices + add-ons) filtered by a status group. */
export function useOrderHistoryInfinite(enabled: boolean, status: string) {
  return useInfiniteQuery({
    queryKey: queryKeys.orderHistoryInfinite(status),
    queryFn: async ({ pageParam }): Promise<HistoryPage<OrderHistoryItem>> => {
      const response = await action<OrderHistoryItem[]>('order_history', {
        page: pageParam,
        limit: 10,
        status: status || undefined,
      })
      return { items: response.obj ?? [], meta: response.meta }
    },
    initialPageParam: 1,
    getNextPageParam: historyNextPage,
    enabled,
    staleTime: 30_000,
  })
}

/** Wallet payments filtered by a status group, with Load more pagination. */
export function usePaymentHistoryInfinite(enabled: boolean, status: string) {
  return useInfiniteQuery({
    queryKey: queryKeys.paymentHistoryInfinite(status),
    queryFn: async ({ pageParam }): Promise<HistoryPage<PaymentHistoryItem>> => {
      const response = await action<PaymentHistoryItem[]>('payment_history', {
        page: pageParam,
        limit: 10,
        status: status || undefined,
      })
      return { items: response.obj ?? [], meta: response.meta }
    },
    initialPageParam: 1,
    getNextPageParam: historyNextPage,
    enabled,
    staleTime: 15_000,
  })
}

/** Terms text plus the caller's acceptance state. */
export function useTerms(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.terms,
    queryFn: async () => (await action<TermsInfo>('terms')).obj,
    enabled,
    staleTime: 60_000,
  })
}

/**
 * Channel membership, checked server-side against Telegram. This hits the
 * Telegram API per configured channel, so it only runs when the account screen
 * explicitly enables it.
 */
export function useChannelCheck(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.channelCheck,
    queryFn: async () => (await action<ChannelCheck>('channel_check')).obj,
    enabled,
    staleTime: 30_000,
    retry: false,
  })
}

/** Support tickets of the caller with the admin answers. */
export function useSupportTickets(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.tickets,
    queryFn: async () => (await action<SupportTicket[]>('ticket_status')).obj ?? [],
    enabled,
    staleTime: 30_000,
  })
}

export function useCountries(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.countries,
    queryFn: async () => (await action<Country[]>('countries')).obj ?? [],
    enabled,
    staleTime: 5 * 60_000,
  })
}

/**
 * Shared options for the service detail. Home prefetches this exact object
 * (same key and queryFn) so the detail screen opens from cache, and both
 * callers respect the same staleTime instead of refetching on every mount.
 */
export function serviceQueryOptions(username: string) {
  return {
    queryKey: queryKeys.service(username),
    queryFn: async () => (await action<ServiceDetail>('service', { username })).obj,
    retry: false,
    staleTime: 20_000,
  }
}

export function useService(username: string, enabled: boolean) {
  return useQuery({
    ...serviceQueryOptions(username),
    enabled: enabled && username.length > 0,
  })
}

/**
 * Price/sufficiency preview of a pending auto-renew spec. The spec is part of
 * the key (serialized), so every field edit is a fresh read; the hook only
 * runs with a complete spec and stays inert on the first sheet step.
 */
export function useAutoRenewPreview(
  username: string,
  idInvoice: string,
  spec: AutoRenewSpec | null,
  enabled: boolean,
) {
  return useQuery({
    queryKey: queryKeys.autoRenewPreview(username, idInvoice, spec ? JSON.stringify(spec) : ''),
    queryFn: async () =>
      (await action<AutoRenewPreview>('auto_extend_preview', {
        username,
        id_invoice: idInvoice,
        ...autoRenewSpecParams(spec as AutoRenewSpec),
      })).obj,
    enabled: enabled && username.length > 0 && idInvoice.length > 0 && spec !== null,
    retry: false,
    staleTime: 0,
  })
}

/**
 * Add-on offers of the service's panel. One retry rides out a transient
 * failure; the detail screen then shows an error with a manual retry instead
 * of silently hiding the add-on card.
 */
export function useExtraOptions(username: string, enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.extraOptions(username),
    queryFn: async () => (await action<ExtraOptions>('extra_options', { username })).obj,
    enabled: enabled && username.length > 0,
    retry: 1,
    staleTime: 30_000,
  })
}

export function useCategories(countryId: string | null) {
  return useQuery({
    queryKey: queryKeys.categories(countryId ?? ''),
    queryFn: async () =>
      (await action<Category[]>('categories', { country_id: countryId ?? '' })).obj ?? [],
    enabled: countryId !== null,
    staleTime: 5 * 60_000,
  })
}

export function useTimeRanges(countryId: string | null) {
  return useQuery({
    queryKey: queryKeys.timeRanges(countryId ?? ''),
    queryFn: async () =>
      (await action<TimeRange[]>('time_ranges', { country_id: countryId ?? '' })).obj ?? [],
    enabled: countryId !== null,
    staleTime: 5 * 60_000,
  })
}

/**
 * Products for a country, optionally narrowed by category and duration.
 * The handler ignores time_range_day=0 ("by volume"), so that duration is
 * filtered client-side by the screen instead.
 */
export function usePlans(
  countryId: string | null,
  categoryId: string | number | null,
  durationDay: number | null,
) {
  return useQuery({
    queryKey: queryKeys.plans(
      countryId ?? '',
      categoryId === null ? '' : String(categoryId),
      durationDay ?? -1,
    ),
    queryFn: async () => {
      const params: ActionParams = { country_id: countryId ?? '' }
      if (categoryId !== null && categoryId !== '' && categoryId !== 0) {
        params.category_id = categoryId
      }
      if (durationDay !== null && durationDay > 0) {
        params.time_range_day = durationDay
      }
      return (await action<Plan[]>('services', params)).obj ?? []
    },
    enabled: countryId !== null,
    staleTime: 60_000,
  })
}

/** Computed custom-volume price and bounds; price is false when not allowed. */
export function useCustomPrice(
  countryId: string | null,
  trafficGb: number,
  timeDays: number,
) {
  return useQuery({
    queryKey: queryKeys.customPrice(countryId ?? '', trafficGb, timeDays),
    queryFn: async () => {
      const response = await action<CustomPrice>('custom_price', {
        country_id: countryId ?? '',
        traffic_gb: trafficGb,
        time_days: timeDays,
      })
      return response.obj
    },
    enabled: countryId !== null,
    staleTime: 30_000,
  })
}

// ---------------------------------------------------------------------------
// Representative console
// ---------------------------------------------------------------------------

/** Role, balance, sale limits and sales-bot identity of the caller. */
export function useAgentOverview(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.agentOverview,
    queryFn: async () => (await action<AgentOverview>('agent_overview')).obj,
    enabled,
    staleTime: 30_000,
  })
}

/** Period turnover, order/service/customer counts, deposits and the 14-day series. */
export function useAgentStats(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.agentStats,
    queryFn: async () => (await action<AgentStats>('agent_stats')).obj,
    enabled,
    staleTime: 30_000,
  })
}

/** Customers of the caller's sales bot, filtered by an id prefix and paginated. */
export function useAgentCustomersInfinite(enabled: boolean, search = '') {
  return useInfiniteQuery({
    queryKey: queryKeys.agentCustomersInfinite(search),
    queryFn: async ({ pageParam }): Promise<AgentCustomersPage> => {
      const response = await action<AgentCustomersPage>('agent_customers', {
        q: search || undefined,
        page: pageParam,
        limit: 10,
      })
      return response.obj
    },
    initialPageParam: 1,
    getNextPageParam: (lastPage) =>
      lastPage && lastPage.page < lastPage.total_pages ? lastPage.page + 1 : undefined,
    enabled,
    staleTime: 30_000,
  })
}

/** One customer's services plus their wallet balance (balance may be null). */
export function useAgentCustomer(enabled: boolean, customerId: string) {
  return useQuery({
    queryKey: queryKeys.agentCustomer(customerId),
    queryFn: async () =>
      (await action<AgentCustomerDetail>('agent_customer', { customer_id: customerId })).obj,
    enabled: enabled && customerId.length > 0,
    retry: false,
    staleTime: 20_000,
  })
}

/** Customer deposits through the sales bot, newest first, with running totals. */
export function useAgentDepositsInfinite(enabled: boolean) {
  return useInfiniteQuery({
    queryKey: queryKeys.agentDepositsInfinite,
    queryFn: async ({ pageParam }): Promise<AgentDepositsPage> => {
      const response = await action<AgentDepositsPage>('agent_deposits', {
        page: pageParam,
        limit: 10,
      })
      return response.obj
    },
    initialPageParam: 1,
    getNextPageParam: (lastPage) =>
      lastPage && lastPage.page < lastPage.total_pages ? lastPage.page + 1 : undefined,
    enabled,
    staleTime: 30_000,
  })
}

/** Current naming prefix and whether the server considers it usable. */
export function useAgentNaming(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.agentNaming,
    queryFn: async () => (await action<AgentNaming>('agent_naming_get')).obj,
    enabled,
    staleTime: 60_000,
  })
}

/** Base volume/time prices (and their minimums) of the caller's sales bot. */
export function useAgentPrices(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.agentPrices,
    queryFn: async () => (await action<AgentPrices>('agent_prices_get')).obj,
    enabled,
    staleTime: 60_000,
  })
}

// ---------------------------------------------------------------------------
// Administrator console (admin_* read actions in api/miniapp.php)
// Read hooks only; mutations live in admin-actions.ts (Task 16).
// ---------------------------------------------------------------------------

export interface AdminUsersParams {
  q?: string
  page?: number
  limit?: number
  phone?: string
  uuid?: string
  targetUserId?: string
  status?: string
  agent?: string
  customer?: string
  minBalance?: string
  maxBalance?: string
}

export interface AdminAgentsFilters {
  q?: string
  agent?: string
  status?: string
  page?: number
  limit?: number
}

export interface AdminServicesParams {
  q?: string
  status?: string
  page?: number
  limit?: number
}

/** Platform-wide counts for the admin overview tab. */
export function useAdminStats(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminStats,
    queryFn: async () =>
      (await action<AdminStatsOverview>('admin_stats_overview', {}, { method: 'GET' })).obj,
    enabled,
    staleTime: 30_000,
  })
}

/** Admin user list with q/phone/uuid/target lookups folded in (M11 param names). */
export function useAdminUsers(enabled: boolean, params: AdminUsersParams = {}) {
  const q = params.q ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  const phone = params.phone ?? ''
  const uuid = params.uuid ?? ''
  const targetUserId = params.targetUserId ?? ''
  const status = params.status ?? ''
  const agent = params.agent ?? ''
  const customer = params.customer ?? ''
  const minBalance = params.minBalance ?? ''
  const maxBalance = params.maxBalance ?? ''
  const filters = { q, page, limit, phone, uuid, targetUserId, status, agent, customer, minBalance, maxBalance }
  return useQuery({
    queryKey: queryKeys.adminUsers(filters),
    queryFn: async () =>
      (
        await action<AdminPage<AdminUserSummary>>(
          'admin_users_list',
          {
            q: q || undefined,
            page,
            limit,
            phone: phone || undefined,
            uuid: uuid || undefined,
            target_user_id: targetUserId || undefined,
            status: status || undefined,
            agent: agent || undefined,
            customer: customer || undefined,
            min_balance: minBalance || undefined,
            max_balance: maxBalance || undefined,
          },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    staleTime: 30_000,
  })
}

/** One admin user detail DTO (hide_panel is null on the read side). */
export function useAdminUserDetail(enabled: boolean, targetUserId: string) {
  return useQuery({
    queryKey: queryKeys.adminUserDetail(targetUserId),
    queryFn: async () =>
      (
        await action<AdminUserDetail>(
          'admin_user_detail',
          { target_user_id: targetUserId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && targetUserId.length > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Main-bot payments of one user, paged. */
export function useAdminUserPayments(enabled: boolean, targetUserId: string, page = 1, limit = 10) {
  return useQuery({
    queryKey: queryKeys.adminUserPayments(targetUserId, page, limit),
    queryFn: async () =>
      (
        await action<AdminUserPaymentsPage>(
          'admin_user_payments',
          { target_user_id: targetUserId, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && targetUserId.length > 0,
    staleTime: 30_000,
  })
}

/** Balance-log entries of one user, paged. */
export function useAdminUserBalanceLog(enabled: boolean, targetUserId: string, page = 1, limit = 10) {
  return useQuery({
    queryKey: queryKeys.adminUserBalanceLog(targetUserId, page, limit),
    queryFn: async () =>
      (
        await action<AdminBalanceLogPage>(
          'admin_user_balance_log',
          { target_user_id: targetUserId, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && targetUserId.length > 0,
    staleTime: 30_000,
  })
}

/** Admin service (invoice) list filtered by q/status, paged. */
export function useAdminServices(enabled: boolean, params: AdminServicesParams = {}) {
  const q = params.q ?? ''
  const status = params.status ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminServices(q, status, page, limit),
    queryFn: async () =>
      (
        await action<AdminPage<AdminServiceSummary>>(
          'admin_services_list',
          { q: q || undefined, status: status || undefined, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    staleTime: 30_000,
  })
}

/** One admin service detail by its string id_invoice token (never a number). */
export function useAdminServiceDetail(enabled: boolean, idInvoice: string) {
  return useQuery({
    queryKey: queryKeys.adminServiceDetail(idInvoice),
    queryFn: async () =>
      (
        await action<AdminServiceDetail>(
          'admin_service_detail',
          { id_invoice: idInvoice },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && idInvoice.length > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/**
 * Receipts list, paged (admin_receipts_list). Default (status omitted)
 * keeps the waiting cart-to-cart list; status 'held' lists paid
 * held_limit receipts for the refund-held action.
 */
export function useAdminReceipts(enabled: boolean, page = 1, limit = 10, status: string = '') {
  return useQuery({
    queryKey: queryKeys.adminReceipts(page, limit, status),
    queryFn: async () =>
      (
        await action<AdminPage<AdminReceiptSummary>>(
          'admin_receipts_list',
          { page, limit, status: status || undefined },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    staleTime: 30_000,
  })
}

/** One receipt image as a Blob; fetched only when the viewer opens. */
export function useReceiptMedia(enabled: boolean, receiptId: string) {
  return useQuery({
    queryKey: queryKeys.adminReceiptMedia(receiptId),
    queryFn: () => actionBlob('admin_receipt_media', { receipt_id: receiptId }, { method: 'GET' }),
    enabled: enabled && receiptId !== '',
    staleTime: 5 * 60_000,
  })
}

/** Waiting subscription remove-requests, paged. */
export function useAdminRemoveRequests(enabled: boolean, page = 1, limit = 10) {
  return useQuery({
    queryKey: queryKeys.adminRemoveRequests(page, limit),
    queryFn: async () =>
      (
        await action<AdminPage<AdminRemoveRequestSummary>>(
          'admin_remove_requests',
          { page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    staleTime: 30_000,
  })
}

export interface AdminProductsParams {
  q?: string
  category?: string
  panelName?: string
  agent?: string
  page?: number
  limit?: number
}

export interface AdminCategoriesParams {
  q?: string
  page?: number
  limit?: number
}

export interface AdminGiftCodesParams {
  q?: string
  page?: number
  limit?: number
}

export interface AdminDiscountsParams {
  q?: string
  page?: number
  limit?: number
}

export interface AdminTicketsParams {
  q?: string
  status?: string
  page?: number
  limit?: number
}

/** Admin product catalog list with filters + panel/category options, paged. */
export function useAdminProducts(enabled: boolean, params: AdminProductsParams = {}) {
  const q = params.q ?? ''
  const category = params.category ?? ''
  const panelName = params.panelName ?? ''
  const agent = params.agent ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminProducts(q, category, panelName, agent, page, limit),
    queryFn: async () =>
      (
        await action<AdminProductsPage>(
          'admin_products_list',
          {
            q: q || undefined,
            category: category || undefined,
            panel_name: panelName || undefined,
            agent: agent || undefined,
            page,
            limit,
          },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** One admin product detail with invoice counts/sums (positive numeric id). */
export function useAdminProductDetail(enabled: boolean, productId: number) {
  return useQuery({
    queryKey: queryKeys.adminProductDetail(productId),
    queryFn: async () =>
      (
        await action<AdminProductDetail>(
          'admin_product_detail',
          { product_id: productId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && productId > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin product categories, paged. */
export function useAdminCategories(enabled: boolean, params: AdminCategoriesParams = {}) {
  const q = params.q ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminCategories(q, page, limit),
    queryFn: async () =>
      (
        await action<AdminCategoryPage>(
          'admin_categories_list',
          { q: q || undefined, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin gift codes, paged. */
export function useAdminGiftCodes(enabled: boolean, params: AdminGiftCodesParams = {}) {
  const q = params.q ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminGiftCodes(q, page, limit),
    queryFn: async () =>
      (
        await action<AdminGiftCodePage>(
          'admin_giftcodes_list',
          { q: q || undefined, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** One admin gift code detail (positive numeric id). */
export function useAdminGiftCodeDetail(enabled: boolean, giftcodeId: number) {
  return useQuery({
    queryKey: queryKeys.adminGiftCodeDetail(giftcodeId),
    queryFn: async () =>
      (
        await action<AdminGiftCode>(
          'admin_giftcodes_detail',
          { giftcode_id: giftcodeId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && giftcodeId > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin discount codes, paged. */
export function useAdminDiscounts(enabled: boolean, params: AdminDiscountsParams = {}) {
  const q = params.q ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminDiscounts(q, page, limit),
    queryFn: async () =>
      (
        await action<AdminDiscountPage>(
          'admin_discounts_list',
          { q: q || undefined, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** One admin discount code detail (positive numeric id). */
export function useAdminDiscountDetail(enabled: boolean, discountId: number) {
  return useQuery({
    queryKey: queryKeys.adminDiscountDetail(discountId),
    queryFn: async () =>
      (
        await action<AdminDiscount>(
          'admin_discounts_detail',
          { discount_id: discountId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && discountId > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin support tickets, paged and filterable by q/status. */
export function useAdminTickets(enabled: boolean, params: AdminTicketsParams = {}) {
  const q = params.q ?? ''
  const status = params.status ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminTickets(q, status, page, limit),
    queryFn: async () =>
      (
        await action<AdminTicketPage>(
          'admin_tickets_list',
          { q: q || undefined, status: status || undefined, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** One admin support ticket detail by its non-empty tracking token. */
export function useAdminTicketDetail(enabled: boolean, tracking: string) {
  return useQuery({
    queryKey: queryKeys.adminTicketDetail(tracking),
    queryFn: async () =>
      (
        await action<AdminTicketSummary>(
          'admin_ticket_detail',
          { tracking },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && tracking.length > 0,
    retry: false,
    staleTime: 30_000,
  })
}

export interface AdminBotTextsParams {
  lang?: string
  q?: string
}

export interface AdminArticlesParams {
  q?: string
  category?: string
  page?: number
  limit?: number
}

export interface AdminAppButtonsParams {
  q?: string
  page?: number
  limit?: number
}

/** Admin settings feature toggles (three allow-listed boolean maps). */
export function useAdminSettings(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminSettings(),
    queryFn: async () =>
      (
        await action<AdminSettings>(
          'admin_settings_get',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Administrator-only advanced settings (browser login, runtime, security, gateways). */
export function useAdminAdvancedSettings(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminAdvancedSettings,
    queryFn: async () =>
      (await action<AdminAdvancedSettings>('admin_advanced_settings_get', {}, { method: 'GET' })).obj,
    enabled,
    staleTime: 30_000,
  })
}

/** Admin bot text overrides, filtered by language and query. */
export function useAdminBotTexts(enabled: boolean, params: AdminBotTextsParams = {}) {
  const lang = params.lang ?? ''
  const q = params.q ?? ''
  return useQuery({
    queryKey: queryKeys.adminBotTexts(lang, q),
    queryFn: async () =>
      (
        await action<AdminBotTextsData>(
          'admin_bot_texts_get',
          { lang: lang || undefined, q: q || undefined },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin education articles, paged and filterable by q/category. */
export function useAdminArticles(enabled: boolean, params: AdminArticlesParams = {}) {
  const q = params.q ?? ''
  const category = params.category ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminArticles(q, category, page, limit),
    queryFn: async () =>
      (
        await action<AdminArticlePage>(
          'admin_articles_list',
          { q: q || undefined, category: category || undefined, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** One admin education article detail (positive numeric id). */
export function useAdminArticleDetail(enabled: boolean, articleId: number) {
  return useQuery({
    queryKey: queryKeys.adminArticleDetail(articleId),
    queryFn: async () =>
      (
        await action<AdminArticle>(
          'admin_article_detail',
          { article_id: articleId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && articleId > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin app buttons, paged and filterable by q. */
export function useAdminAppButtons(enabled: boolean, params: AdminAppButtonsParams = {}) {
  const q = params.q ?? ''
  const page = params.page ?? 1
  const limit = params.limit ?? 10
  return useQuery({
    queryKey: queryKeys.adminAppButtons(q, page, limit),
    queryFn: async () =>
      (
        await action<AdminAppButtonPage>(
          'admin_app_buttons_list',
          { q: q || undefined, page, limit },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin forced-join channels plus the report channel setting. */
export function useAdminChannels(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminChannels(),
    queryFn: async () =>
      (
        await action<AdminChannelsData>(
          'admin_channels_list',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin accounts list (never exposes usernames or password hashes). */
export function useAdminAccounts(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminAccounts(),
    queryFn: async () =>
      (
        await action<AdminAccountsData>(
          'admin_accounts_list',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin shop switches plus the global sale percent. */
export function useAdminShopSettings(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminShopSettings(),
    queryFn: async () =>
      (
        await action<AdminShopSettings>(
          'admin_shop_settings_get',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin deposit autoconfirm, exclusions, and per-role limits. */
export function useAdminDepositSettings(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminDepositSettings(),
    queryFn: async () =>
      (
        await action<AdminDepositSettings>(
          'admin_deposit_settings_get',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Admin card-to-card settings plus masked card list. */
export function useAdminCardSettings(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminCardSettings(),
    queryFn: async () =>
      (
        await action<AdminCardSettings>(
          'admin_card_settings_get',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Global test-account limit shared by every user. */
export function useAdminTestLimits(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminTestLimits(),
    queryFn: async () =>
      (
        await action<AdminTestLimits>(
          'admin_test_limits_get',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Change-location caps: free and paid allowances. */
export function useAdminChangeLocationLimits(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminChangeLocationLimits(),
    queryFn: async () =>
      (
        await action<AdminChangeLocationLimits>(
          'admin_change_location_limits_get',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Lottery, wheel, and affiliate reward settings. */
export function useAdminRewardsSettings(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminRewardsSettings(),
    queryFn: async () =>
      (
        await action<AdminRewardsSettings>(
          'admin_rewards_settings_get',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Smart messaging rules list. */
export function useAdminSmartRules(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminSmartRules(),
    queryFn: async () =>
      (
        await action<AdminSmartRulesData>(
          'admin_smart_rules_list',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** One smart messaging rule with message/button and send counters (positive numeric id). */
export function useAdminSmartRuleDetail(enabled: boolean, ruleId: number) {
  return useQuery({
    queryKey: queryKeys.adminSmartRuleDetail(ruleId),
    queryFn: async () =>
      (
        await action<AdminSmartRuleDetail>(
          'admin_smart_rule_detail',
          { rule_id: ruleId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && ruleId > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Support departments for smart-rule targeting and tickets. */
export function useAdminDepartments(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminDepartments(),
    queryFn: async () =>
      (
        await action<AdminDepartmentsData>(
          'admin_departments_list',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Broadcast composer options: message types, audiences, agents, buttons, panels and limits. */
export function useAdminBroadcastMeta(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminBroadcastMeta(),
    queryFn: async () =>
      (await action<AdminBroadcastMeta>('admin_broadcast_meta', {}, { method: 'GET' })).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Live state of the manual and smart broadcast queues, polled while visible. */
export function useAdminBroadcastStatus(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminBroadcastStatus(),
    queryFn: async () =>
      (await action<AdminBroadcastStatus>('admin_broadcast_status', {}, { method: 'GET' })).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
    refetchInterval: 15_000,
  })
}

/** Mass-balance option allow-lists and per-group target counts. */
export function useAdminMassBalanceMeta(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminMassBalanceMeta(),
    queryFn: async () =>
      (await action<AdminMassBalanceMeta>('admin_users_mass_balance_meta', {}, { method: 'GET' })).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Pending subscription import requests awaiting an administrator decision. */
export function useAdminImportRequests(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminImportRequests(),
    queryFn: async () =>
      (await action<AdminImportRequestsData>('admin_import_requests', {}, { method: 'GET' })).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Manual-sale config inventory of one panel plus its panel/product pickers. */
export function useAdminManualConfigs(enabled: boolean, panelName: string, page: number) {
  return useQuery({
    queryKey: queryKeys.adminManualConfigs(panelName, page),
    queryFn: async () =>
      (await action<AdminManualConfigsData>('admin_manual_configs_list', { panel_name: panelName || undefined, page }, { method: 'GET' })).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** Target customer, panel/product pickers and the exact server price of one manual order. */
export function useAdminManualOrderMeta(
  enabled: boolean,
  targetUserId: number,
  panelName: string,
  productId: number,
) {
  return useQuery({
    queryKey: queryKeys.adminManualOrderMeta(targetUserId, panelName, productId),
    queryFn: async () =>
      (await action<AdminManualOrderMeta>('admin_manual_order_meta', {
        target_user_id: targetUserId || undefined,
        panel_name: panelName || undefined,
        product_id: productId || undefined,
      }, { method: 'GET' })).obj,
    enabled,
    retry: false,
    staleTime: 15_000,
  })
}

export function useAdminUserTransferPreview(
  enabled: boolean,
  fromUserId: string,
  toUserId: string,
) {
  return useQuery({
    queryKey: queryKeys.adminUserTransferPreview(fromUserId, toUserId),
    queryFn: async () =>
      (await action<AdminUserTransferPreview>('admin_user_transfer_preview', {
        from_user_id: fromUserId,
        to_user_id: toUserId,
      }, { method: 'GET' })).obj,
    enabled: enabled && fromUserId !== '' && toUserId !== '',
    retry: false,
    staleTime: 0,
  })
}

export function useAdminPanels(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminPanels(),
    queryFn: async () =>
      (
        await action<AdminPanelsData>(
          'admin_panels_list',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

export function useAdminPanelCredentials(panelName: string) {
  return useQuery({
    queryKey: queryKeys.adminPanelCredentials(panelName),
    queryFn: async () =>
      (
        await action<AdminPanelCredentials>(
          'admin_panel_credentials_get',
          { panel_name: panelName },
          { method: 'GET' },
        )
      ).obj,
    enabled: panelName !== '',
    retry: false,
    staleTime: 30_000,
  })
}

/**
 * One panel's full detail DTO addressed by id (§D): operational fields,
 * masked credentials, read-only prices and inbound counters. Credential
 * values never leave the server; the write editors stay separate.
 */
export function useAdminPanelDetail(enabled: boolean, panelId: number) {
  return useQuery({
    queryKey: queryKeys.adminPanelDetail(panelId),
    queryFn: async () =>
      (
        await action<AdminPanelDetail>(
          'admin_panel_detail',
          { panel_id: panelId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && panelId > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Stored inbound selection plus the live Marzban catalogue of one panel (§F). */
export function useAdminPanelInbounds(enabled: boolean, panelName: string) {
  return useQuery({
    queryKey: queryKeys.adminPanelInbounds(panelName),
    queryFn: async () =>
      (
        await action<AdminPanelInbounds>(
          'admin_panel_inbounds_get',
          { panel_name: panelName },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && panelName !== '',
    retry: false,
    staleTime: 15_000,
  })
}

/**
 * Delete preflight of one panel (§A), opened after a 409 panel_in_use: counts,
 * guards, reachability and the local pair matrix. Read-only and always fresh.
 */
export function useAdminPanelDeleteOptions(enabled: boolean, panelId: number) {
  return useQuery({
    queryKey: queryKeys.adminPanelDeleteOptions(panelId),
    queryFn: async () =>
      (
        await action<AdminPanelDeleteOptions>(
          'admin_panel_delete_options',
          { panel_id: panelId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && panelId > 0,
    retry: false,
    staleTime: 0,
  })
}

export function useAdminGatewayCredentials(gateway: string) {
  return useQuery({
    queryKey: queryKeys.adminGatewayCredentials(gateway),
    queryFn: async () =>
      (
        await action<AdminGatewayCredentials>(
          'admin_gateway_credentials_get',
          { gateway_name: gateway },
          { method: 'GET' },
        )
      ).obj,
    enabled: gateway !== '',
    retry: false,
    staleTime: 30_000,
  })
}

export function useAdminAgentCredentials() {
  return useQuery({
    queryKey: queryKeys.adminAgentCredentials(),
    queryFn: async () =>
      (await action<AdminAgentCredentials>('admin_agent_credentials_get', {}, { method: 'GET' })).obj,
    retry: false,
    staleTime: 30_000,
  })
}

/** Representative list filtered by q/role/status, paged; stats are global. */
export function useAdminAgents(enabled: boolean, filters: AdminAgentsFilters = {}) {
  const q = filters.q ?? ''
  const agent = filters.agent ?? ''
  const status = filters.status ?? ''
  const page = filters.page ?? 1
  const limit = filters.limit ?? 20
  return useQuery({
    queryKey: queryKeys.adminAgents({ q, agent, status, page, limit }),
    queryFn: async () =>
      (
        await action<AdminAgentPage>(
          'admin_agents_list',
          {
            q: q || undefined,
            agent: agent || undefined,
            status: status || undefined,
            page,
            limit,
          },
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

/** One representative's settings, limits, bot, queue card and sales stats. */
export function useAdminAgentDetail(enabled: boolean, targetUserId: string) {
  return useQuery({
    queryKey: queryKeys.adminAgent(targetUserId),
    queryFn: async () =>
      (
        await action<AdminAgentDetail>(
          'admin_agent_detail',
          { target_user_id: targetUserId },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && targetUserId.length > 0,
    retry: false,
    staleTime: 30_000,
  })
}

/** Representative approval queue filtered by status. */
export function useAdminAgentRequests(enabled: boolean, status: string) {
  return useQuery({
    queryKey: queryKeys.adminAgentRequests(status),
    queryFn: async () =>
      (
        await action<AdminAgentRequestsPage>(
          'admin_agent_requests_list',
          { status, page: 1, limit: 20 },
          { method: 'GET' },
        )
      ).obj,
    enabled: enabled && status.length > 0,
    retry: false,
    staleTime: 30_000,
  })
}

export function useAdminKeyboard(lang: string) {
  return useQuery({
    queryKey: queryKeys.adminKeyboard(lang),
    queryFn: async () =>
      (await action<AdminKeyboardData>('admin_keyboard_get', { lang }, { method: 'GET' })).obj,
    retry: false,
    staleTime: 30_000,
  })
}

export function useAdminCronStatus(enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.adminCronStatus(),
    queryFn: async () =>
      (
        await action<AdminCronStatus>(
          'admin_cron_status',
          {},
          { method: 'GET' },
        )
      ).obj,
    enabled,
    retry: false,
    staleTime: 30_000,
  })
}

export function useAdminPanelMigrateStatus() {
  return useQuery({
    queryKey: queryKeys.adminPanelMigrateStatus(),
    queryFn: async () =>
      (await action<AdminPanelMigrateStatus>('admin_panel_migrate_status', {}, { method: 'GET' })).obj,
    retry: false,
    staleTime: 30_000,
  })
}

