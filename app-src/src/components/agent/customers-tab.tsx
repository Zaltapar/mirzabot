import { ChevronRight, RefreshCw, Search, UserRound, Users, Wallet } from 'lucide-react'
import { useMemo, useState } from 'react'

import { formatAgentTime } from '../../lib/agent'
import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import {
  useAgentCustomer,
  useAgentCustomersInfinite,
} from '../../lib/queries'
import { statusBadgeVariant, statusLabelKey } from '../../lib/status'
import { haptic } from '../../lib/telegram'
import type { AgentCustomerInvoice } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { usePullToRefresh } from '../../lib/use-pull-to-refresh'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { AgentPullIndicator } from './shared'

function CustomerInvoice({ invoice }: { invoice: AgentCustomerInvoice }) {
  const { t, lang } = useI18n()
  return (
    <li className="rounded-xl border border-border bg-background p-3">
      <div className="flex items-center justify-between gap-2">
        <bdi dir="ltr" className="min-w-0 truncate font-mono text-xs font-semibold">
          {invoice.username || '—'}
        </bdi>
        <Badge variant={statusBadgeVariant(invoice.status)} className="shrink-0">
          {t(statusLabelKey(invoice.status))}
        </Badge>
      </div>
      <div className="mt-1 flex items-center justify-between gap-2 text-[11px] text-muted-foreground">
        <span className="truncate">{formatAgentTime(invoice.time_sell, lang) || '—'}</span>
        <Amount value={invoice.price} showUnit={false} className="shrink-0 font-medium" />
      </div>
      {invoice.note ? (
        <p className="mt-1 truncate text-[11px] text-muted-foreground">{invoice.note}</p>
      ) : null}
      {invoice.volume || invoice.service_time ? (
        <p className="mt-1 flex flex-wrap gap-x-3 text-[10px] text-muted-foreground">
          {invoice.volume ? (
            <span>
              {t('agent.volume')}: <bdi dir="ltr">{invoice.volume}</bdi>
            </span>
          ) : null}
          {invoice.service_time ? (
            <span>
              {t('agent.time')}: <bdi dir="ltr">{invoice.service_time}</bdi>
            </span>
          ) : null}
        </p>
      ) : null}
    </li>
  )
}

function CustomerSheet({ customerId, onClose }: { customerId: string | null; onClose: () => void }) {
  const { t } = useI18n()
  const detail = useAgentCustomer(customerId !== null, customerId ?? '')

  return (
    <Sheet
      open={customerId !== null}
      onClose={onClose}
      title={t('agent.customerTitle')}
      description={
        customerId ? (
          <bdi dir="ltr" className="font-mono">
            {customerId}
          </bdi>
        ) : undefined
      }
    >
      {detail.isPending ? (
        <ListSkeleton rows={3} />
      ) : detail.isError || !detail.data ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(detail.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void detail.refetch()}
        />
      ) : (
        <>
          <div className="flex items-center justify-between gap-2 rounded-2xl bg-muted/60 p-3">
            <span className="flex items-center gap-2 text-xs text-muted-foreground">
              <Wallet className="size-4" aria-hidden />
              {t('agent.walletBalance')}
            </span>
            {detail.data.balance == null ? (
              <span className="text-xs text-muted-foreground">{t('agent.walletUnavailable')}</span>
            ) : (
              <Amount value={detail.data.balance} className="text-sm font-bold" />
            )}
          </div>

          <p className="mt-4 mb-2 text-xs font-medium text-muted-foreground">
            {t('agent.customerServices')}
          </p>
          {detail.data.invoices?.length === 0 ? (
            <p className="rounded-xl border border-dashed border-border p-3 text-center text-[11px] text-muted-foreground">
              {t('agent.customerNoServices')}
            </p>
          ) : (
            <ul className="space-y-2">
              {(detail.data.invoices ?? []).map((invoice, index) => (
                <CustomerInvoice
                  key={invoice.id_invoice || `${invoice.username}-${index}`}
                  invoice={invoice}
                />
              ))}
            </ul>
          )}
        </>
      )}
    </Sheet>
  )
}

export function AgentCustomersTab() {
  const { t, lang } = useI18n()
  const [query, setQuery] = useState('')
  const [selected, setSelected] = useState<string | null>(null)
  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  const customers = useAgentCustomersInfinite(true, search)
  const rows = useMemo(
    () => (customers.data?.pages ?? []).flatMap((page) => page.items ?? []),
    [customers.data],
  )
  const total = customers.data?.pages[0]?.total ?? rows.length

  const pull = usePullToRefresh<HTMLDivElement>({
    onRefresh: () => customers.refetch(),
    disabled: customers.isPending,
  })

  return (
    <div className="space-y-3">
      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <input
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('agent.searchCustomers')}
          aria-label={t('common.search')}
          className="h-11 w-full rounded-xl border border-border bg-card pe-3 ps-9 text-sm outline-none transition-shadow placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring"
        />
      </div>

      <div ref={pull.ref}>
        <AgentPullIndicator
          pull={pull.pull}
          refreshing={pull.refreshing}
          threshold={pull.threshold}
        />

        {customers.isPending ? (
          <ListSkeleton rows={4} />
        ) : customers.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(customers.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void customers.refetch()}
          />
        ) : rows.length === 0 ? (
          <EmptyState
            icon={Users}
            title={t('agent.customersEmpty')}
            description={t('agent.customersEmptyDesc')}
          />
        ) : (
          <>
            <p className="mb-2 text-[11px] text-muted-foreground">
              {t('services.showingCount', {
                loaded: formatNumber(rows.length, lang),
                total: formatNumber(total, lang),
              })}
            </p>
            <ul className="space-y-2">
              {rows.map((item) => (
                <li key={item.customer_id}>
                  <button
                    type="button"
                    onClick={() => {
                      haptic.selection()
                      setSelected(item.customer_id)
                    }}
                    className="flex w-full items-center gap-3 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                  >
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary">
                      <UserRound className="size-4" aria-hidden />
                    </span>
                    <span className="min-w-0 flex-1">
                      <bdi dir="ltr" className="block truncate font-mono text-sm font-semibold">
                        {item.customer_id}
                      </bdi>
                      <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-muted-foreground">
                        <span>
                          {t('agent.customerOrders', {
                            count: formatNumber(item.orders, lang),
                          })}
                        </span>
                        <span aria-hidden>·</span>
                        <span className="inline-flex items-center gap-1">
                          {t('agent.customerPaid')}:
                          <Amount value={item.paid_sum} showUnit={false} />
                        </span>
                      </span>
                    </span>
                    <span className="shrink-0 text-end">
                      <span className="block text-[10px] text-muted-foreground">
                        {t('agent.lastActivity')}
                      </span>
                      <span className="block text-[11px]">
                        {item.last_activity
                          ? formatUnixDate(item.last_activity, lang)
                          : t('agent.noActivity')}
                      </span>
                    </span>
                    <ChevronRight
                      className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
                      aria-hidden
                    />
                  </button>
                </li>
              ))}
            </ul>

            {customers.hasNextPage ? (
              <Button
                variant="outline"
                className="mt-4 w-full"
                disabled={customers.isFetchingNextPage}
                onClick={() => {
                  haptic.selection()
                  void customers.fetchNextPage()
                }}
              >
                {customers.isFetchingNextPage ? (
                  <>
                    <RefreshCw className="size-4 animate-spin" aria-hidden />
                    {t('services.loadingMore')}
                  </>
                ) : (
                  t('services.loadMore')
                )}
              </Button>
            ) : (
              <p className="mt-4 text-center text-[11px] text-muted-foreground">
                {t('services.noMore')}
              </p>
            )}
          </>
        )}
      </div>

      <CustomerSheet customerId={selected} onClose={() => setSelected(null)} />
    </div>
  )
}
