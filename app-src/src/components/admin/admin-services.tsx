import { ChevronLeft, ChevronRight, Package, Search } from 'lucide-react'
import { useEffect, useState } from 'react'

import { formatHistoryDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { useAdminServices } from '../../lib/queries'
import { statusLabelKey } from '../../lib/status'
import { haptic } from '../../lib/telegram'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { AdminServiceDetailSheet } from './admin-service-detail'
import { AdminRemoveRequestsSection } from './admin-remove-requests'

const PAGE_LIMIT = 10

/**
 * Administrator orders tab: the services (invoice) list with q/status
 * lookups and prev/next paging, followed by the remove-requests
 * sub-section. The backend reports `pages: 0` for an empty result set, so
 * the pager treats 0 as "no next page" instead of page 1 of 0.
 */
export function AdminServices() {
  const { t, lang } = useI18n()
  const [query, setQuery] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<string | null>(null)

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  const statusSearch = useDebouncedValue(status.trim(), 300)

  useEffect(() => {
    setPage(1)
  }, [search, statusSearch])

  const services = useAdminServices(true, {
    q: search,
    status: statusSearch,
    page,
    limit: PAGE_LIMIT,
  })
  const statusText = (status: string): string => {
    const key = statusLabelKey(status)
    return key === 'status.unknown' ? status || '—' : t(key)
  }
  const rows = services.data?.items ?? []
  const total = services.data?.total ?? rows.length
  const pages = services.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  return (
    <div className="space-y-3" data-testid="admin-services">
      <div className="grid grid-cols-[1fr_12rem] gap-2">
        <div className="relative">
          <Search
            className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden
          />
          <Input
            id="admin-service-search"
            type="search"
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder={t('admin.searchServices')}
            aria-label={t('common.search')}
            className="h-11 pe-3 ps-9"
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="admin-service-status" className="sr-only">
            {t('admin.statusFilter')}
          </Label>
          <Input
            id="admin-service-status"
            dir="ltr"
            autoComplete="off"
            value={status}
            onChange={(event) => setStatus(event.target.value)}
            placeholder={t('admin.statusFilter')}
            className="h-11"
          />
        </div>
      </div>

      {services.isPending ? (
        <ListSkeleton rows={4} />
      ) : services.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(services.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void services.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Package}
          title={t('admin.servicesEmpty')}
          description={t('admin.servicesEmptyDesc')}
        />
      ) : (
        <>
          <p className="text-[11px] text-muted-foreground">
            {t('services.showingCount', {
              loaded: formatNumber(rows.length, lang),
              total: formatNumber(total, lang),
            })}
          </p>
          <ul className="space-y-2">
            {rows.map((item) => (
              <li key={item.id_invoice}>
                <button
                  type="button"
                  onClick={() => {
                    haptic.selection()
                    setSelected(item.id_invoice)
                  }}
                  className="flex w-full items-center gap-3 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                >
                  <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-tint text-brand">
                    <Package className="size-4" aria-hidden />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex items-center justify-between gap-2">
                      <bdi dir="ltr" className="min-w-0 truncate font-mono text-sm font-semibold">
                        {item.username || item.id_invoice}
                      </bdi>
                      <Badge className="shrink-0">{statusText(item.status)}</Badge>
                    </span>
                    <span className="mt-0.5 block truncate text-[11px] text-muted-foreground">
                      {item.product || '—'} · {item.location || '—'} ·{' '}
                      {formatHistoryDate(item.time_sell, lang) || '—'}
                    </span>
                    {item.note ? (
                      <span className="mt-0.5 block truncate text-[11px] text-muted-foreground">
                        {item.note}
                      </span>
                    ) : null}
                  </span>
                  <span className="shrink-0">
                    <Amount value={item.price} showUnit={false} className="text-sm font-bold" />
                  </span>
                  <ChevronRight
                    className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
                    aria-hidden
                  />
                </button>
              </li>
            ))}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || services.isFetching}
              onClick={() => {
                haptic.selection()
                setPage((value) => Math.max(1, value - 1))
              }}
            >
              <ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />
              {t('common.prev')}
            </Button>
            <span className="text-[11px] text-muted-foreground">
              {t('common.pageOf', {
                page: formatNumber(page, lang),
                total: formatNumber(totalPages, lang),
              })}
            </span>
            <Button
              variant="outline"
              size="sm"
              disabled={pages === 0 || page >= pages || services.isFetching}
              onClick={() => {
                haptic.selection()
                if (pages > 0) setPage((value) => Math.min(pages, value + 1))
              }}
            >
              {t('common.next')}
              <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
            </Button>
          </div>
        </>
      )}

      <AdminServiceDetailSheet idInvoice={selected} onClose={() => setSelected(null)} />

      <div className="pt-2">
        <AdminRemoveRequestsSection />
      </div>
    </div>
  )
}
