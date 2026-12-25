import { useQueryClient } from '@tanstack/react-query'
import {
  CalendarClock,
  ChevronRight,
  CreditCard,
  MessageSquareText,
  RefreshCw,
  Search,
  SearchX,
} from 'lucide-react'
import { useMemo, useState } from 'react'
import { Link } from 'react-router'

import { EmptyServiceArt } from '../components/brand/EmptyServiceArt'
import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { StatusDot } from '../components/ui/status-dot'
import { EmptyState, ErrorState, ListSkeleton } from '../components/ui/state'
import { cn } from '../lib/cn'
import { apiErrorMessage } from '../lib/error-message'
import { localizeDigits } from '../lib/format'
import { useI18n, type TranslationKey } from '../lib/i18n'
import { serviceQueryOptions, useInvoicesInfinite } from '../lib/queries'
import { useSession } from '../lib/session'
import { statusBadgeVariant, statusLabelKey } from '../lib/status'
import { haptic } from '../lib/telegram'
import type { InvoiceSummary } from '../lib/types'
import { useDebouncedValue } from '../lib/use-debounced-value'
import { usePullToRefresh } from '../lib/use-pull-to-refresh'

type StatusFilter = 'all' | 'active' | 'expired' | 'limited' | 'onHold'

const FILTERS: Array<{ id: StatusFilter; labelKey: TranslationKey }> = [
  { id: 'all', labelKey: 'services.all' },
  { id: 'active', labelKey: 'status.active' },
  { id: 'expired', labelKey: 'status.expired' },
  { id: 'limited', labelKey: 'status.limited' },
  { id: 'onHold', labelKey: 'status.onHold' },
]

function matchesFilter(status: string, filter: StatusFilter): boolean {
  if (filter === 'all') return true
  return statusLabelKey(status) === `status.${filter}`
}

function ServiceCard({ invoice }: { invoice: InvoiceSummary }) {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  // Hover/focus warms the same cached detail the screen will use; staleTime
  // keeps it from refetching when the card is actually opened.
  const prefetchDetail = () => {
    if (!invoice.username) return
    void queryClient.prefetchQuery(serviceQueryOptions(invoice.username))
  }
  return (
    <Link
      to={`/services/${encodeURIComponent(invoice.username)}`}
      onClick={() => haptic.selection()}
      onMouseEnter={prefetchDetail}
      onFocus={prefetchDetail}
      className="block rounded-2xl border border-border bg-card p-4 shadow-sm transition-colors hover:bg-muted active:opacity-80"
    >
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0 flex-1">
          <div className="flex min-w-0 items-center gap-2">
            <StatusDot status={invoice.status} />
            <bdi dir="ltr" className="truncate font-mono text-sm font-semibold">
              {invoice.display_name || invoice.real_username || invoice.product_name || (invoice.is_imported ? t('service.importedService') : invoice.username)}
            </bdi>
            <Badge variant={statusBadgeVariant(invoice.status)} className="shrink-0">
              {t(statusLabelKey(invoice.status))}
            </Badge>
          </div>
          <p className="mt-1.5 flex items-center gap-1.5 text-xs text-muted-foreground">
            <CalendarClock className="size-3.5 shrink-0" aria-hidden />
            <span className="truncate">
              {t('service.expire')}: {localizeDigits(invoice.expire, lang)}
            </span>
          </p>
          {invoice.note ? (
            <p className="mt-1 flex items-center gap-1.5 text-xs text-muted-foreground">
              <MessageSquareText className="size-3.5 shrink-0" aria-hidden />
              <span className="truncate">{invoice.note}</span>
            </p>
          ) : null}
        </div>
        <ChevronRight
          className="mt-1 size-4 shrink-0 text-muted-foreground rtl:rotate-180"
          aria-hidden
        />
      </div>
    </Link>
  )
}

export function ServicesScreen() {
  const { t, lang } = useI18n()
  const session = useSession()
  const ready = session.status === 'ready'

  const [query, setQuery] = useState('')
  const [filter, setFilter] = useState<StatusFilter>('all')
  const search = useDebouncedValue(query.trim(), 300)

  const invoices = useInvoicesInfinite(ready, search)
  const rows = useMemo(
    () => (invoices.data?.pages ?? []).flatMap((page) => page.invoices ?? []),
    [invoices.data],
  )
  const total = invoices.data?.pages[0]?.meta?.totalItems ?? rows.length
  const visible = useMemo(
    () => rows.filter((invoice) => matchesFilter(invoice.status, filter)),
    [rows, filter],
  )

  const pull = usePullToRefresh<HTMLDivElement>({
    onRefresh: () => invoices.refetch(),
    disabled: !ready || invoices.isPending,
  })

  const hasFilters = search !== '' || filter !== 'all'
  const clearFilters = () => {
    haptic.selection()
    setQuery('')
    setFilter('all')
  }

  return (
    <Page title={t('services.title')} subtitle={t('services.subtitle')}>
      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <input
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('services.searchPlaceholder')}
          aria-label={t('common.search')}
          className="h-11 w-full rounded-xl border border-border bg-card pe-3 ps-9 text-sm outline-none transition-shadow placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring"
        />
      </div>

      <div
        className="-mx-4 mt-3 flex gap-2 overflow-x-auto px-4 pb-1"
        role="group"
        aria-label={t('services.title')}
      >
        {FILTERS.map((item) => (
          <button
            key={item.id}
            type="button"
            aria-pressed={filter === item.id}
            onClick={() => {
              haptic.selection()
              setFilter(item.id)
            }}
            className={cn(
              'min-h-11 shrink-0 rounded-full border px-3 py-2.5 text-xs font-medium transition-colors',
              filter === item.id
                ? 'border-primary bg-primary text-primary-foreground'
                : 'border-border bg-card text-foreground hover:bg-muted',
            )}
          >
            {t(item.labelKey)}
          </button>
        ))}
      </div>

      <div ref={pull.ref} className="mt-2">
        <div
          className="flex items-center justify-center overflow-hidden text-[11px] text-muted-foreground transition-[height]"
          style={{ height: pull.refreshing ? 36 : pull.pull }}
          aria-live="polite"
        >
          {pull.refreshing ? (
            <span className="flex items-center gap-2">
              <RefreshCw className="size-3.5 animate-spin" aria-hidden />
              {t('services.refreshing')}
            </span>
          ) : pull.pull > 0 ? (
            <span>{t(pull.pull >= pull.threshold ? 'services.release' : 'services.pull')}</span>
          ) : null}
        </div>

        {session.status !== 'ready' ? (
          <SessionNotice rows={3} icon={CreditCard} />
        ) : invoices.isPending ? (
          <ListSkeleton rows={4} />
        ) : invoices.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(invoices.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void invoices.refetch()}
          />
        ) : rows.length === 0 ? (
          <EmptyState
            art={<EmptyServiceArt size={160} />}
            title={t('services.empty')}
            description={t('services.emptyDesc')}
            action={
              <Link
                to="/plans"
                className="inline-flex min-h-11 items-center rounded-xl bg-primary px-4 text-xs font-medium text-primary-foreground"
              >
                {t('home.quickPlans')}
              </Link>
            }
          />
        ) : visible.length === 0 ? (
          <EmptyState
            icon={SearchX}
            title={t('services.filterEmpty')}
            description={t('services.filterEmptyDesc')}
            action={
              <Button variant="outline" size="sm" onClick={clearFilters}>
                {t('services.clearFilters')}
              </Button>
            }
          />
        ) : (
          <>
            <p className="mb-2 text-[11px] text-muted-foreground">
              {filter === 'all'
                ? t('services.showingCount', {
                    loaded: localizeDigits(String(rows.length), lang),
                    total: localizeDigits(String(total), lang),
                  })
                : null}
            </p>
            <ul className="space-y-3">
              {visible.map((invoice) => (
                <li key={invoice.username}>
                  <ServiceCard invoice={invoice} />
                </li>
              ))}
            </ul>
          </>
        )}

        {ready && !invoices.isPending && !invoices.isError ? (
          invoices.hasNextPage ? (
            <Button
              variant="outline"
              className="mt-4 w-full"
              disabled={invoices.isFetchingNextPage}
              onClick={() => {
                haptic.selection()
                void invoices.fetchNextPage()
              }}
            >
              {invoices.isFetchingNextPage ? (
                <>
                  <RefreshCw className="size-4 animate-spin" aria-hidden />
                  {t('services.loadingMore')}
                </>
              ) : (
                t('services.loadMore')
              )}
            </Button>
          ) : rows.length > 0 ? (
            <p className="mt-4 text-center text-[11px] text-muted-foreground">
              {t('services.noMore')}
            </p>
          ) : null
        ) : null}

        {hasFilters && visible.length > 0 ? (
          <div className="mt-3 text-center">
            <Button variant="ghost" size="sm" onClick={clearFilters}>
              {t('services.clearFilters')}
            </Button>
          </div>
        ) : null}
      </div>
    </Page>
  )
}
