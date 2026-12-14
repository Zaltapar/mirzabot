import { useQueryClient } from '@tanstack/react-query'
import {
  Clock,
  CreditCard,
  History,
  Plus,
  RefreshCw,
  Wallet,
} from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router'
import { toast } from 'sonner'

import { TopUpSheet } from '../components/buy/top-up-sheet'
import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { Amount } from '../components/ui/amount'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent } from '../components/ui/card'
import { Skeleton } from '../components/ui/skeleton'
import { EmptyState, ErrorState, ListSkeleton } from '../components/ui/state'
import { action } from '../lib/api'
import { DEFAULT_MIN_TOPUP } from '../lib/buying'
import { cn } from '../lib/cn'
import { formatGregorianDate } from '../lib/dates'
import { apiErrorMessage } from '../lib/error-message'
import { formatNumber } from '../lib/format'
import { useI18n } from '../lib/i18n'
import { queryKeys, usePaymentHistory, useUserInfo } from '../lib/queries'
import { useSession } from '../lib/session'
import { haptic, onResume } from '../lib/telegram'
import type { PaymentHistoryItem, UserInfo } from '../lib/types'
import { usePullToRefresh } from '../lib/use-pull-to-refresh'
import {
  isPaymentPaid,
  isPaymentPending,
  paymentMethodKey,
  paymentStatusKey,
  paymentStatusVariant,
} from '../lib/wallet'

export function WalletScreen() {
  const { t, lang } = useI18n()
  const session = useSession()
  const queryClient = useQueryClient()
  const ready = session.status === 'ready'

  const userInfo = useUserInfo(ready)
  const history = usePaymentHistory(ready)
  const [topUpOpen, setTopUpOpen] = useState(false)
  const [checking, setChecking] = useState(false)

  const rows = useMemo(() => history.data ?? [], [history.data])
  const pendingRows = useMemo(() => rows.filter(isPaymentPending), [rows])
  const balance = Number(userInfo.data?.balance ?? 0) || 0

  const refetchInfo = userInfo.refetch
  const refetchHistory = history.refetch

  /**
   * Re-reads the balance and the payment list from the API. A payment is only
   * reported as done when payment_history says paid - never from the gateway
   * returning to the app.
   */
  const reconcile = useCallback(
    async (manual: boolean) => {
      if (checking) return
      setChecking(true)
      try {
        const previousPending = new Set(
          (queryClient.getQueryData<PaymentHistoryItem[]>(queryKeys.paymentHistory) ?? [])
            .filter(isPaymentPending)
            .map((row) => row.id_order),
        )
        const [info, list] = await Promise.all([
          action<UserInfo>('user_info'),
          action<PaymentHistoryItem[]>('payment_history'),
        ])
        const next = list.obj ?? []
        queryClient.setQueryData(queryKeys.userInfo, info.obj)
        queryClient.setQueryData(queryKeys.paymentHistory, next)
        // The History screen caches the same payments under a paged key.
        void queryClient.invalidateQueries({
          queryKey: [...queryKeys.paymentHistory, 'infinite'],
        })
        const resolved = next.filter(
          (row) => previousPending.has(row.id_order) && isPaymentPaid(row),
        )
        if (resolved.length > 0) {
          haptic.notification('success')
          toast.success(t('wallet.paymentConfirmed'))
        } else if (manual) {
          haptic.selection()
          toast.info(previousPending.size > 0 ? t('wallet.notConfirmed') : t('wallet.nothingPending'))
        }
      } catch (error) {
        if (manual) {
          haptic.notification('error')
          toast.error(apiErrorMessage(error, t))
        }
      } finally {
        setChecking(false)
      }
    },
    [checking, queryClient, t],
  )

  // Returning from a gateway page or the bot chat re-checks silently: a
  // pending row that turned paid is the only thing worth announcing.
  useEffect(() => {
    if (!ready) return
    return onResume(() => {
      void reconcile(false)
    })
  }, [ready, reconcile])

  const pull = usePullToRefresh<HTMLDivElement>({
    onRefresh: async () => {
      await Promise.all([refetchInfo(), refetchHistory()])
    },
    disabled: !ready || history.isPending,
  })

  return (
    <Page title={t('wallet.title')} subtitle={t('wallet.subtitle')}>
      <Card>
        <CardContent className="p-5">
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0">
              <p className="text-xs text-muted-foreground">{t('common.balance')}</p>
              <div className="mt-1 flex items-baseline gap-1 text-2xl font-bold tabular-nums">
                {!ready ? (
                  '—'
                ) : userInfo.isPending ? (
                  <Skeleton className="h-8 w-36" />
                ) : userInfo.isError ? (
                  <span className="text-base font-medium text-muted-foreground">
                    {t('common.unknown')}
                  </span>
                ) : (
                  <>
                    {formatNumber(balance, lang)}
                    <span className="text-sm font-normal text-muted-foreground">
                      {t('common.toman')}
                    </span>
                  </>
                )}
              </div>
              <p className="mt-1 text-[11px] text-muted-foreground">{t('wallet.balanceHint')}</p>
            </div>
            <Wallet className="size-8 shrink-0 text-brand" aria-hidden />
          </div>
          <Button
            className="mt-3 w-full"
            size="lg"
            disabled={!ready}
            onClick={() => {
              haptic.selection()
              setTopUpOpen(true)
            }}
          >
            <Plus className="size-4" aria-hidden />
            {t('wallet.topup')}
          </Button>
        </CardContent>
      </Card>

      <div className="mt-4">
        <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
          <h2 className="flex min-w-0 items-center gap-2 text-sm font-semibold">
            <History className="size-4 shrink-0 text-brand" aria-hidden />
            {t('wallet.history')}
          </h2>
          <div className="flex items-center gap-1">
            <Link
              to="/history?tab=payments"
              onClick={() => haptic.selection()}
              className="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-2 py-1.5 text-xs font-medium text-brand transition-colors hover:bg-muted"
            >
              <History className="size-3.5" aria-hidden />
              {t('history.entry')}
            </Link>
            <Button
              variant="ghost"
              size="sm"
              disabled={!ready || checking}
              onClick={() => void reconcile(true)}
            >
              <RefreshCw className={cn('size-3.5', checking && 'animate-spin')} aria-hidden />
              {checking ? t('wallet.checking') : t('wallet.checkStatus')}
            </Button>
          </div>
        </div>

        {pendingRows.length > 0 ? (
          <div className="mb-3 rounded-2xl border border-warning/30 bg-warning/10 p-3 text-warning-foreground">
            <p className="flex items-center gap-2 text-xs font-medium">
              <Clock className="size-4 shrink-0" aria-hidden />
              {t('wallet.pendingTitle', { count: formatNumber(pendingRows.length, lang) })}
            </p>
            <p className="mt-1 text-[11px] leading-5 opacity-90">{t('wallet.pendingDesc')}</p>
          </div>
        ) : null}

        <div ref={pull.ref}>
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
            <SessionNotice rows={3} icon={Wallet} />
          ) : history.isPending ? (
            <ListSkeleton rows={4} className="[&>*]:min-h-21" />
          ) : history.isError ? (
            <ErrorState
              title={t('errors.title')}
              message={apiErrorMessage(history.error, t)}
              retryLabel={t('common.retry')}
              onRetry={() => void history.refetch()}
            />
          ) : rows.length === 0 ? (
            <EmptyState
              icon={History}
              title={t('wallet.empty')}
              description={t('wallet.emptyDesc')}
            />
          ) : (
            <ul className="space-y-2">
              {rows.map((row) => {
                const methodKey = paymentMethodKey(row.Payment_Method)
                return (
                  <li
                    key={row.id_order}
                    className={cn(
                      'rounded-2xl border bg-card p-3 shadow-sm',
                      isPaymentPending(row) ? 'border-warning/30' : 'border-border',
                    )}
                  >
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0 flex-1">
                        <p className="flex items-center gap-2 text-sm font-medium">
                          <CreditCard className="size-4 shrink-0 text-brand" aria-hidden />
                          <span className="truncate">
                            {methodKey ? t(methodKey) : row.Payment_Method || t('common.unknown')}
                          </span>
                        </p>
                        <bdi
                          dir="ltr"
                          className="mt-0.5 block truncate font-mono text-[10px] text-muted-foreground"
                        >
                          {row.id_order}
                        </bdi>
                        <p className="mt-1 text-[11px] text-muted-foreground">
                          {formatGregorianDate(row.time, lang)}
                        </p>
                      </div>
                      <div className="flex shrink-0 flex-col items-end gap-1">
                        <Amount value={row.price} className="text-sm font-semibold" />
                        <Badge variant={paymentStatusVariant(row)}>
                          {t(paymentStatusKey(row))}
                        </Badge>
                      </div>
                    </div>
                  </li>
                )
              })}
            </ul>
          )}
        </div>
      </div>

      {topUpOpen ? (
        <TopUpSheet
          needed={DEFAULT_MIN_TOPUP}
          balance={balance}
          onClose={() => setTopUpOpen(false)}
          onCredited={() => {
            void refetchInfo()
            void refetchHistory()
            void queryClient.invalidateQueries({
              queryKey: [...queryKeys.paymentHistory, 'infinite'],
            })
          }}
        />
      ) : null}
    </Page>
  )
}
