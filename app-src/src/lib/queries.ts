import { useQuery } from '@tanstack/react-query'

import { action } from './api'
import type {
  Country,
  InvoiceSummary,
  PaginationMeta,
  ServiceDetail,
  UserInfo,
} from './types'

export const queryKeys = {
  userInfo: ['user_info'] as const,
  invoices: (page: number, query: string) => ['invoices', page, query] as const,
  countries: ['countries'] as const,
  service: (username: string) => ['service', username] as const,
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
