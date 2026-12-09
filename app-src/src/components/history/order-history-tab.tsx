import { Package, ReceiptText, RefreshCw, Wrench } from 'lucide-react'
import { useMemo, useState } from 'react'

import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { SessionNotice } from '../layout/session-notice'
import { apiErrorMessage } from '../../lib/error-message'
import { formatHistoryDate } from '../../lib/dates'
import { formatNumber } from '../../lib/format'
import {
  orderDisplayStatus,
  orderStatusKey,
  orderStatusVariant,
  serviceTypeKey,
} from '../../lib/history'
import { useI18n } from '../../lib/i18n'
import { useOrderHistoryInfinite } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { OrderHistoryItem } from '../../lib/types'
import { usePullToRefresh } from '../../lib/use-pull-to-refresh'
import { StatusChips, type StatusChipOption } from './status-chips'

type OrderFilter = '' | 'pending' | 'active' | 'expired' | 'removed'

const FILTERS: ReadonlyArray<StatusChipOption<OrderFilter>> = [
  { id: '', labelKey: 'history.filterAll' },
  { id: 'pending', labelKey: 'history.filterPending' },
  { id: 'active', labelKey: 'history.filterActive' },
  { id: 'expired', labelKey: 'history.filterExpired' },
  { id: 'removed', labelKey: 'history.filterRemoved' },
]

function OrderCard({ item }: { item: OrderHistoryItem }) {
  const { t, lang } = useI18n()
  const typeKey = item.kind === 'service' ? serviceTypeKey(item.product) : null
  const product = typeKey ? t(typeKey) : item.product || t('common.unknown')
  const displayStatus = orderDisplayStatus(item)
  const Icon = item.kind === 'service' ? Wrench : ReceiptText
  return (
    <li className="rounded-2xl border border-border bg-card p-3 shadow-sm">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0 flex-1">
          <p className="flex min-w-0 items-center gap-2 text-sm font-medium">
            <Icon className="size-4 shrink-0 text-primary" aria-hidden />
            <span className="truncate">{product}</span>
          </p>
          <bdi
            dir="ltr"
            className="mt-0.5 block truncate font-mono text-[10px] text-muted-foreground"
          >
            {item.username || item.id}
          </bdi>
          <p className="mt-1 text-[11px] text-muted-foreground">
            {formatHistoryDate(item.time, lang) || t('common.unknown')}
          </p>
        </div>
        <div className="flex shrink-0 flex-col items-end gap-1">
          <Amount value={item.price} className="text-sm font-semibold" />
          <Badge variant={orderStatusVariant(displayStatus)}>{t(orderStatusKey(displayStatus))}</Badge>
        </div>
      </div>
    </li>
  )
}

export function OrderHistoryTab({ ready }: { ready: boolean }) {
  const { t, lang } = useI18n()
  const [filter, setFilter] = useState<OrderFilter>('')
  const orders = useOrderHistoryInfinite(ready, filter)

  // Pages are offset slices of a re-sorted server list, so a row can appear
  // twice (and duplicate React keys) across pages: keep the first occurrence.
  const rows = useMemo(() => {
    const seen = new Set<string>()
    const items: OrderHistoryItem[] = []
    for (const page of orders.data?.pages ?? []) {
      for (const item of page.items ?? []) {
        const key = `${item.kind}-${item.id}`
        if (seen.has(key)) continue
        seen.add(key)
        items.push(item)
      }
    }
    return items
  }, [orders.data])
  const total = orders.data?.pages[0]?.meta?.totalItems ?? rows.length

  const pull = usePullToRefresh<HTMLDivElement>({
    onRefresh: () => orders.refetch(),
    disabled: !ready || orders.isPending,
  })

  return (
    <div>
      <StatusChips options={FILTERS} value={filter} onChange={setFilter} label={t('history.tabOrders')} />

      <div ref={pull.ref} className="mt-3">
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

        {!ready ? (
          <SessionNotice rows={3} icon={Package} />
        ) : orders.isPending ? (
          <ListSkeleton rows={4} />
        ) : orders.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(orders.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void orders.refetch()}
          />
        ) : rows.length === 0 ? (
          <EmptyState
            icon={Package}
            title={filter ? t('history.filterEmpty') : t('history.ordersEmpty')}
            description={filter ? t('history.filterEmptyDesc') : t('history.ordersEmptyDesc')}
            action={
              filter ? (
                <Button variant="outline" size="sm" onClick={() => setFilter('')}>
                  {t('history.filterAll')}
                </Button>
              ) : undefined
            }
          />
        ) : (
          <>
            <p className="mb-2 text-[11px] text-muted-foreground">
              {t('history.showingCount', {
                loaded: formatNumber(rows.length, lang),
                total: formatNumber(total, lang),
              })}
            </p>
            <ul className="space-y-2">
              {rows.map((item) => (
                <OrderCard key={`${item.kind}-${item.id}`} item={item} />
              ))}
            </ul>
          </>
        )}

        {ready && !orders.isPending && !orders.isError ? (
          orders.hasNextPage ? (
            <Button
              variant="outline"
              className="mt-4 w-full"
              disabled={orders.isFetchingNextPage}
              onClick={() => {
                haptic.selection()
                void orders.fetchNextPage()
              }}
            >
              {orders.isFetchingNextPage ? (
                <>
                  <RefreshCw className="size-4 animate-spin" aria-hidden />
                  {t('history.loadingMore')}
                </>
              ) : (
                t('history.loadMore')
              )}
            </Button>
          ) : rows.length > 0 ? (
            <p className="mt-4 text-center text-[11px] text-muted-foreground">
              {t('history.noMore')}
            </p>
          ) : null
        ) : null}
      </div>
    </div>
  )
}
