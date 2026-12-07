import { useInfiniteQuery, useQuery } from '@tanstack/react-query'

import { action, type ActionParams } from './api'
import type {
  Category,
  ChannelCheck,
  Country,
  CustomPrice,
  FeatureStatus,
  InvoiceSummary,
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
  categories: (countryId: string) => ['categories', countryId] as const,
  timeRanges: (countryId: string) => ['time_ranges', countryId] as const,
  plans: (countryId: string, categoryId: string, durationDay: number) =>
    ['plans', countryId, categoryId, durationDay] as const,
  customPrice: (countryId: string, trafficGb: number, timeDays: number) =>
    ['custom_price', countryId, trafficGb, timeDays] as const,
  paymentHistory: ['payment_history'] as const,
  terms: ['terms'] as const,
  channelCheck: ['channel_check'] as const,
  tickets: ['tickets'] as const,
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

export function useService(username: string, enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.service(username),
    queryFn: async () => (await action<ServiceDetail>('service', { username })).obj,
    enabled: enabled && username.length > 0,
    retry: false,
    staleTime: 20_000,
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
