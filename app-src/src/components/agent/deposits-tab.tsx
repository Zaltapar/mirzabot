import { History, RefreshCw, Wallet } from 'lucide-react'
import { useMemo } from 'react'

import { formatGregorianDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { useAgentDepositsInfinite } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AgentDepositItem, PaymentHistoryItem } from '../../lib/types'
import { usePullToRefresh } from '../../lib/use-pull-to-refresh'
import {
  paymentMethodKey,
  paymentStatusKey,
  paymentStatusVariant,
} from '../../lib/wallet'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { AgentInfoRow, AgentPullIndicator, AgentSection } from './shared'

/** Deposit rows carry the same payment fields; only the wallet extras differ. */
function asPayment(item: AgentDepositItem): PaymentHistoryItem {
  return {
    id_order: item.id_order,
    price: item.price,
    Payment_Method: item.Payment_Method,
    payment_Status: item.payment_Status,
    time: item.time,
    reconciled: null,
    refunded_at: null,
  }
}

export function AgentDepositsTab() {
  const { t, lang } = useI18n()
  const deposits = useAgentDepositsInfinite(true)
  const rows = useMemo(
    () => (deposits.data?.pages ?? []).flatMap((page) => page.items ?? []),
    [deposits.data],
  )
  const firstPage = deposits.data?.pages[0]
  const totals = firstPage?.totals
  const total = firstPage?.total ?? rows.length

  const pull = usePullToRefresh<HTMLDivElement>({
    onRefresh: () => deposits.refetch(),
    disabled: deposits.isPending,
  })

  return (
    <div className="space-y-3">
      <AgentSection title={t('agent.depositsTotal')} icon={Wallet}>
        <AgentInfoRow label={t('agent.depositsConfirmed')}>
          <Amount value={totals?.confirmed_sum ?? 0} />
        </AgentInfoRow>
        <AgentInfoRow label={t('agent.depositsPending')}>
          <span className="inline-flex items-center gap-1">
            <Badge variant="warning">
              {formatNumber(totals?.pending_count ?? 0, lang)}
            </Badge>
            <Amount value={totals?.pending_sum ?? 0} />
          </span>
        </AgentInfoRow>
      </AgentSection>

      <div ref={pull.ref}>
        <AgentPullIndicator
          pull={pull.pull}
          refreshing={pull.refreshing}
          threshold={pull.threshold}
        />

        {deposits.isPending ? (
          <ListSkeleton rows={4} />
        ) : deposits.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(deposits.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void deposits.refetch()}
          />
        ) : rows.length === 0 ? (
          <EmptyState
            icon={History}
            title={t('agent.depositsEmpty')}
            description={t('agent.depositsEmptyDesc')}
          />
        ) : (
          <>
            <p className="mb-2 text-[11px] text-muted-foreground">
              {t('agent.depositCount', { count: formatNumber(total, lang) })}
            </p>
            <ul className="space-y-2">
              {rows.map((item, index) => {
                const payment = asPayment(item)
                const methodKey = paymentMethodKey(item.Payment_Method)
                return (
                  <li
                    key={item.id_order || index}
                    className="rounded-2xl border border-border bg-card p-3 shadow-sm"
                  >
                    <div className="flex items-center justify-between gap-2">
                      <bdi dir="ltr" className="min-w-0 truncate font-mono text-xs font-semibold">
                        {item.id_order || '—'}
                      </bdi>
                      <Badge variant={paymentStatusVariant(payment)} className="shrink-0">
                        {t(paymentStatusKey(payment))}
                      </Badge>
                    </div>
                    <div className="mt-1 flex items-center justify-between gap-2">
                      <Amount value={item.price} className="text-sm font-bold" />
                      <span className="min-w-0 truncate text-[11px] text-muted-foreground">
                        {methodKey ? t(methodKey) : item.Payment_Method || '—'}
                        {' · '}
                        {formatGregorianDate(item.time, lang) || '—'}
                      </span>
                    </div>
                  </li>
                )
              })}
            </ul>

            {deposits.hasNextPage ? (
              <Button
                variant="outline"
                className="mt-4 w-full"
                disabled={deposits.isFetchingNextPage}
                onClick={() => {
                  haptic.selection()
                  void deposits.fetchNextPage()
                }}
              >
                {deposits.isFetchingNextPage ? (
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
    </div>
  )
}
