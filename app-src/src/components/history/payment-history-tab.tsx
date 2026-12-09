import { CreditCard, RefreshCw } from 'lucide-react'
import { useMemo, useState } from 'react'

import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { SessionNotice } from '../layout/session-notice'
import { apiErrorMessage } from '../../lib/error-message'
import { formatHistoryDate } from '../../lib/dates'
import { formatNumber } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { usePaymentHistoryInfinite } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { PaymentHistoryItem } from '../../lib/types'
import { usePullToRefresh } from '../../lib/use-pull-to-refresh'
import {
  paymentMethodKey,
  paymentStatusKey,
  paymentStatusVariant,
} from '../../lib/wallet'
import { StatusChips, type StatusChipOption } from './status-chips'

type PaymentFilter = '' | 'pending' | 'paid' | 'failed' | 'refunded'

const FILTERS: ReadonlyArray<StatusChipOption<PaymentFilter>> = [
  { id: '', labelKey: 'history.filterAll' },
  { id: 'pending', labelKey: 'history.filterPending' },
  { id: 'paid', labelKey: 'history.filterPaid' },
  { id: 'failed', labelKey: 'history.filterFailed' },
  { id: 'refunded', labelKey: 'history.filterRefunded' },
]

function PaymentCard({ item }: { item: PaymentHistoryItem }) {
  const { t, lang } = useI18n()
  const methodKey = paymentMethodKey(item.Payment_Method)
  return (
    <li className="rounded-2xl border border-border bg-card p-3 shadow-sm">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0 flex-1">
          <p className="flex items-center gap-2 text-sm font-medium">
            <CreditCard className="size-4 shrink-0 text-primary" aria-hidden />
            <span className="truncate">
              {methodKey ? t(methodKey) : item.Payment_Method || t('common.unknown')}
            </span>
          </p>
          <bdi
            dir="ltr"
            className="mt-0.5 block truncate font-mono text-[10px] text-muted-foreground"
          >
            {item.id_order}
          </bdi>
          <p className="mt-1 text-[11px] text-muted-foreground">
            {formatHistoryDate(item.time, lang) || t('common.unknown')}
          </p>
        </div>
        <div className="flex shrink-0 flex-col items-end gap-1">
          <Amount value={item.price} className="text-sm font-semibold" />
          <Badge variant={paymentStatusVariant(item)}>{t(paymentStatusKey(item))}</Badge>
        </div>
      </div>
    </li>
  )
}

export function PaymentHistoryTab({ ready }: { ready: boolean }) {
  const { t, lang } = useI18n()
  const [filter, setFilter] = useState<PaymentFilter>('')
  const payments = usePaymentHistoryInfinite(ready, filter)

  // Offset pages over a re-sorted list can repeat a row; keep the first one.
  const rows = useMemo(() => {
    const seen = new Set<string>()
    const items: PaymentHistoryItem[] = []
    for (const page of payments.data?.pages ?? []) {
      for (const item of page.items ?? []) {
        if (seen.has(item.id_order)) continue
        seen.add(item.id_order)
        items.push(item)
      }
    }
    return items
  }, [payments.data])
  const total = payments.data?.pages[0]?.meta?.totalItems ?? rows.length

  const pull = usePullToRefresh<HTMLDivElement>({
    onRefresh: () => payments.refetch(),
    disabled: !ready || payments.isPending,
  })

  return (
    <div>
      <StatusChips
        options={FILTERS}
        value={filter}
        onChange={setFilter}
        label={t('history.tabPayments')}
      />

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
          <SessionNotice rows={3} icon={CreditCard} />
        ) : payments.isPending ? (
          <ListSkeleton rows={4} />
        ) : payments.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(payments.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void payments.refetch()}
          />
        ) : rows.length === 0 ? (
          <EmptyState
            icon={CreditCard}
            title={filter ? t('history.filterEmpty') : t('history.paymentsEmpty')}
            description={filter ? t('history.filterEmptyDesc') : t('history.paymentsEmptyDesc')}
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
                <PaymentCard key={item.id_order} item={item} />
              ))}
            </ul>
          </>
        )}

        {ready && !payments.isPending && !payments.isError ? (
          payments.hasNextPage ? (
            <Button
              variant="outline"
              className="mt-4 w-full"
              disabled={payments.isFetchingNextPage}
              onClick={() => {
                haptic.selection()
                void payments.fetchNextPage()
              }}
            >
              {payments.isFetchingNextPage ? (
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
