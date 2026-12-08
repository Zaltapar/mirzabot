import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CreditCard, Wallet } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { toast } from 'sonner'

import { ApiError } from '../../lib/api'
import { purchasePlan, type PurchaseInput } from '../../lib/buying'
import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKeys, persistentIdempotencyKey } from '../../lib/idempotency'
import { durationLabel, trafficLabel } from '../../lib/plan-text'
import { queryKeys, useUserInfo } from '../../lib/queries'
import { renewService } from '../../lib/service-actions'
import { useSession } from '../../lib/session'
import { haptic, isTelegram } from '../../lib/telegram'
import type { Country, Plan, PurchaseResult, RenewResult } from '../../lib/types'
import { useMainButton } from '../../lib/use-telegram'
import { PurchaseSuccessArt } from '../brand/PurchaseSuccessArt'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { Skeleton } from '../ui/skeleton'
import { CardCheckoutSheet } from './card-checkout-sheet'
import { SummaryRow } from './summary-row'
import { TopUpSheet } from './top-up-sheet'

export interface CheckoutItem {
  country: Country
  product?: Plan
  custom?: { trafficGb: number; timeDays: number }
  /** Display price from the API (server re-prices the order). */
  price: number
  title: string
  trafficGb: number
  timeDays: number
  /** When set, the checkout renews this existing service instead of buying. */
  renewUsername?: string
}

const USERNAME_PATTERN = /^[a-z][a-z0-9_]{2,32}$/i

function isValidUsername(value: string): boolean {
  return USERNAME_PATTERN.test(value) && !value.endsWith('_')
}

/** Business failure messages from the purchase handler get dictionary text. */
function purchaseErrorMessage(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    switch (error.message) {
      case 'terms_required':
        return t('checkout.termsRequired')
      case 'channel_required':
        return t('checkout.channelRequired')
      case 'feature_disabled':
        return t('checkout.featureDisabled')
    }
    // The renew handler reports a short wallet balance as HTTP 402.
    if (error.status === 402 || error.message === 'insufficient_balance') {
      return t('checkout.insufficientBalance')
    }
    // Business 403s (product unavailable, invalid volume) are not session
    // expiry; surface the server's localized message instead.
    if (
      error.code === 'unauthorized' &&
      error.message !== 'Token invalid' &&
      error.message !== 'Token expired'
    ) {
      return error.message
    }
    // Localized business errors (e.g. insufficient balance) arrive as 5xx.
    if (error.code === 'server' && error.message && !/^Request failed/.test(error.message)) {
      return error.message
    }
  }
  return apiErrorMessage(error, t)
}

/** Business errors that the account screen can resolve (terms / channel). */
function purchaseErrorTarget(error: unknown): 'terms' | 'channel' | null {
  if (!(error instanceof ApiError)) return null
  if (error.message === 'terms_required') return 'terms'
  if (error.message === 'channel_required') return 'channel'
  return null
}

type CheckoutOutcome =
  | { kind: 'purchase'; result: PurchaseResult }
  | { kind: 'renew'; result: RenewResult }

/**
 * Checkout sheet for one selected plan (or one renewal). Success is only shown
 * after the API confirms; a shortfall opens the wallet top-up sheet.
 *
 * While the mutation is in flight every close path is blocked. The
 * idempotency key is persisted per order intent, so closing and retrying the
 * same intent can never charge twice.
 */
export function CheckoutSheet({ item, onClose }: { item: CheckoutItem; onClose: () => void }) {
  const { t, lang } = useI18n()
  const session = useSession()
  const userInfo = useUserInfo(session.status === 'ready')
  const queryClient = useQueryClient()
  const navigate = useNavigate()

  const isRenew = Boolean(item.renewUsername)
  const [customUsername, setCustomUsername] = useState('')
  const [note, setNote] = useState('')
  const [topUpOpen, setTopUpOpen] = useState(false)
  const [cardOpen, setCardOpen] = useState(false)
  const [outcome, setOutcome] = useState<CheckoutOutcome | null>(null)

  const mounted = useRef(true)
  useEffect(() => {
    mounted.current = true
    return () => {
      mounted.current = false
    }
  }, [])

  const inTelegram = isTelegram()
  const balance = userInfo.data ? Number(userInfo.data.balance) : null
  const shortfall = balance !== null ? Math.max(0, item.price - balance) : 0
  const needsTopUp = balance !== null && balance < item.price
  const trimmedUsername = customUsername.trim()
  const usernameInvalid =
    item.country.is_username && trimmedUsername !== '' && !isValidUsername(trimmedUsername)
  // Without a known balance the shortfall cannot be computed: block paying
  // until user_info resolves (the balance row offers a retry on failure).
  const balanceUnavailable = userInfo.isPending || balance === null

  // One payload for both payment modes: the server validates it identically.
  const purchaseInput = useMemo<PurchaseInput>(
    () => ({
      countryId: item.country.id,
      serviceId: item.product?.id,
      customService: item.custom,
      customUsername:
        item.country.is_username && trimmedUsername ? trimmedUsername : undefined,
      customNote: item.country.is_note && note.trim() ? note.trim() : undefined,
    }),
    [item, trimmedUsername, note],
  )

  const checkout = useMutation({
    mutationFn: async (): Promise<CheckoutOutcome> => {
      if (isRenew) {
        const intent = JSON.stringify({
          username: item.renewUsername,
          product: item.product?.id ?? null,
          custom: item.custom ?? null,
        })
        const key = persistentIdempotencyKey('renew', intent)
        const result = await renewService(
          {
            username: item.renewUsername ?? '',
            productId: item.product?.id,
            customService: item.custom,
          },
          key,
        )
        return { kind: 'renew', result }
      }

      const key = persistentIdempotencyKey('checkout', JSON.stringify(purchaseInput))
      const result = await purchasePlan(purchaseInput, key)
      return { kind: 'purchase', result }
    },
    onSuccess: (completed) => {
      clearIdempotencyKeys(completed.kind === 'renew' ? 'renew' : 'checkout')
      haptic.notification('success')
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      if (item.renewUsername) {
        void queryClient.invalidateQueries({ queryKey: queryKeys.service(item.renewUsername) })
      }
      // A late success (sheet already gone) must still inform the user and
      // refresh the caches; it never navigates by itself.
      if (mounted.current) {
        setOutcome(completed)
      } else {
        toast.success(
          completed.kind === 'renew'
            ? t('checkout.renewSuccessTitle')
            : t('checkout.successTitle'),
        )
      }
    },
    onError: (error) => {
      haptic.notification('error')
      void userInfo.refetch()
      if (!mounted.current) toast.error(apiErrorMessage(error, t))
    },
  })

  const primaryAction = () => {
    if (checkout.isPending) return
    if (needsTopUp) {
      if (isRenew) {
        // Renewals keep their wallet/top-up flow: the card checkout buys a
        // new service, it cannot renew an existing one.
        setTopUpOpen(true)
        return
      }
      // Card payment covers the full price without touching the wallet; the
      // top-up sheet stays available as the secondary choice.
      setCardOpen(true)
      return
    }
    checkout.mutate()
  }

  const primaryDisabled = checkout.isPending || usernameInvalid || balanceUnavailable

  useMainButton(
    !outcome && !topUpOpen && !cardOpen
      ? {
          text: needsTopUp
            ? isRenew
              ? t('checkout.topUp')
              : t('checkout.cardPay')
            : isRenew
              ? t('checkout.renew')
              : t('checkout.pay'),
          enabled: !primaryDisabled,
          progress: checkout.isPending,
          onClick: primaryAction,
        }
      : null,
  )

  const errorTarget = checkout.isError ? purchaseErrorTarget(checkout.error) : null
  const renewExpiry =
    outcome?.kind === 'renew' ? formatUnixDate(outcome.result.expire, lang) : ''

  return (
    <>
      <Sheet
        open
        onClose={onClose}
        canClose={!checkout.isPending}
        title={
          outcome
            ? outcome.kind === 'renew'
              ? t('checkout.renewSuccessTitle')
              : t('checkout.successTitle')
            : isRenew
              ? t('checkout.renew')
              : t('checkout.title')
        }
        description={isRenew ? item.renewUsername : item.title}
      >
        {outcome ? (
          outcome.kind === 'renew' ? (
            <div className="space-y-4 text-center">
              <PurchaseSuccessArt size={96} className="mx-auto" />
              <div>
                <p className="text-lg font-bold">{t('checkout.renewSuccessTitle')}</p>
                <p className="mt-1 text-sm leading-6 text-muted-foreground">
                  {t('checkout.renewSuccessDesc')}
                </p>
              </div>
              <div className="rounded-2xl border border-border bg-background/60 p-3 text-start">
                <SummaryRow label={t('checkout.username')}>
                  <bdi dir="ltr" className="font-mono">
                    {outcome.result.username || item.renewUsername}
                  </bdi>
                </SummaryRow>
                <SummaryRow label={t('checkout.newExpiry')}>
                  {renewExpiry || t('service.noExpiry')}
                </SummaryRow>
                {Number(outcome.result.price) > 0 ? (
                  <SummaryRow label={t('checkout.price')}>
                    <Amount value={Number(outcome.result.price)} />
                  </SummaryRow>
                ) : null}
                {outcome.result.warning ? (
                  <p className="mt-2 rounded-xl bg-amber-500/10 p-2 text-[11px] leading-5 text-amber-700 dark:text-amber-400">
                    {outcome.result.warning === 'bookkeeping_failed'
                      ? t('checkout.bookkeepingWarning')
                      : outcome.result.warning}
                  </p>
                ) : null}
              </div>
              <div className="grid gap-2">
                <Button
                  onClick={() => {
                    const target = `/services/${encodeURIComponent(
                      outcome.result.username || item.renewUsername || '',
                    )}`
                    onClose()
                    navigate(target)
                  }}
                >
                  <CreditCard className="size-4" aria-hidden />
                  {t('checkout.viewService')}
                </Button>
                <Button variant="outline" onClick={onClose}>
                  {t('common.done')}
                </Button>
              </div>
            </div>
          ) : (
            <div className="space-y-4 text-center">
              <PurchaseSuccessArt size={96} className="mx-auto" />
              <div>
                <p className="text-lg font-bold">{t('checkout.successTitle')}</p>
                <p className="mt-1 text-sm leading-6 text-muted-foreground">
                  {t('checkout.successDesc')}
                </p>
              </div>
              <div className="rounded-2xl border border-border bg-background/60 p-3 text-start">
                <SummaryRow label={t('checkout.username')}>
                  <bdi dir="ltr" className="font-mono">
                    {outcome.result.service.username}
                  </bdi>
                </SummaryRow>
                <SummaryRow label={t('checkout.orderId')}>
                  <bdi dir="ltr" className="font-mono text-xs">
                    {outcome.result.order_id}
                  </bdi>
                </SummaryRow>
              </div>
              <div className="grid gap-2">
                <Button
                  onClick={() => {
                    const target = `/services/${encodeURIComponent(outcome.result.service.username)}`
                    onClose()
                    navigate(target)
                  }}
                >
                  <CreditCard className="size-4" aria-hidden />
                  {t('checkout.viewService')}
                </Button>
                <Button variant="outline" onClick={onClose}>
                  {t('common.done')}
                </Button>
              </div>
            </div>
          )
        ) : (
          <div className="space-y-4">
            <div className="rounded-2xl border border-border bg-background/60 p-3">
              {isRenew ? (
                <SummaryRow label={t('checkout.renewFor')}>
                  <bdi dir="ltr" className="font-mono">
                    {item.renewUsername}
                  </bdi>
                </SummaryRow>
              ) : null}
              <SummaryRow label={t('checkout.plan')}>{item.title}</SummaryRow>
              <SummaryRow label={t('checkout.country')}>{item.country.name}</SummaryRow>
              <SummaryRow label={t('plans.traffic')}>
                {trafficLabel(item.trafficGb, t, lang)}
              </SummaryRow>
              <SummaryRow label={t('plans.duration')}>
                {durationLabel(item.timeDays, t, lang)}
              </SummaryRow>
              <div className="mt-1 border-t border-border pt-1">
                <SummaryRow label={t('checkout.price')} strong>
                  <Amount value={item.price} />
                </SummaryRow>
              </div>
            </div>

            {!isRenew && item.country.is_username ? (
              <div className="space-y-1.5">
                <Label htmlFor="checkout-username">{t('checkout.username')}</Label>
                <Input
                  id="checkout-username"
                  dir="ltr"
                  value={customUsername}
                  onChange={(event) => setCustomUsername(event.target.value)}
                  placeholder={t('checkout.usernamePlaceholder')}
                  maxLength={33}
                  autoCapitalize="none"
                  autoCorrect="off"
                  spellCheck={false}
                  aria-invalid={usernameInvalid}
                  disabled={checkout.isPending}
                />
                <p
                  className={
                    usernameInvalid
                      ? 'text-[11px] text-destructive'
                      : 'text-[11px] text-muted-foreground'
                  }
                >
                  {usernameInvalid ? t('checkout.usernameInvalid') : t('checkout.usernameHint')}
                </p>
              </div>
            ) : null}

            {!isRenew && item.country.is_note ? (
              <div className="space-y-1.5">
                <Label htmlFor="checkout-note">{t('checkout.note')}</Label>
                <Textarea
                  id="checkout-note"
                  value={note}
                  onChange={(event) => setNote(event.target.value)}
                  placeholder={t('checkout.notePlaceholder')}
                  maxLength={300}
                  disabled={checkout.isPending}
                />
              </div>
            ) : null}

            <div className="rounded-2xl border border-border bg-background/60 p-3">
              <div className="flex items-center justify-between gap-3 text-sm">
                <span className="flex items-center gap-2 text-muted-foreground">
                  <Wallet className="size-4" aria-hidden />
                  {t('checkout.balance')}
                </span>
                {userInfo.isPending ? (
                  <Skeleton className="h-4 w-20" />
                ) : balance !== null ? (
                  <Amount value={balance} />
                ) : (
                  <Button variant="ghost" size="sm" onClick={() => void userInfo.refetch()}>
                    {t('common.retry')}
                  </Button>
                )}
              </div>
              {needsTopUp ? (
                <div className="mt-2 flex items-center justify-between gap-3 rounded-xl bg-amber-500/10 p-2.5 text-xs text-amber-700 dark:text-amber-400">
                  <span>{t('checkout.shortfall')}</span>
                  <Amount value={shortfall} className="font-semibold" />
                </div>
              ) : null}
            </div>

            {checkout.isError ? (
              <div
                role="alert"
                className="space-y-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs text-destructive"
              >
                <div className="flex items-start gap-2">
                  <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                  <p className="leading-5">{purchaseErrorMessage(checkout.error, t)}</p>
                </div>
                {errorTarget ? (
                  <Link
                    to="/account"
                    onClick={onClose}
                    className="inline-flex items-center gap-1 rounded-lg border border-destructive/30 px-2 py-1 font-medium underline-offset-2 hover:underline"
                  >
                    {errorTarget === 'terms'
                      ? t('checkout.openAccount')
                      : t('checkout.joinChannels')}
                  </Link>
                ) : null}
              </div>
            ) : null}

            {!inTelegram ? (
              <div className="space-y-2">
                <Button
                  className="w-full"
                  size="lg"
                  onClick={primaryAction}
                  disabled={primaryDisabled}
                >
                  {checkout.isPending
                    ? t('checkout.processing')
                    : needsTopUp
                      ? isRenew
                        ? t('checkout.topUp')
                        : t('checkout.cardPay')
                      : isRenew
                        ? t('checkout.renew')
                        : t('checkout.pay')}
                </Button>
                {!isRenew && !needsTopUp ? (
                  <Button
                    variant="outline"
                    className="w-full"
                    onClick={() => setCardOpen(true)}
                    disabled={checkout.isPending || usernameInvalid}
                  >
                    <CreditCard className="size-4" aria-hidden />
                    {t('checkout.cardPay')}
                  </Button>
                ) : null}
                {needsTopUp ? (
                  <Button variant="secondary" className="w-full" onClick={() => setTopUpOpen(true)}>
                    <Wallet className="size-4" aria-hidden />
                    {t('checkout.topUp')}
                  </Button>
                ) : null}
              </div>
            ) : (
              <div className="space-y-2">
                {!isRenew && !needsTopUp ? (
                  <Button
                    variant="outline"
                    className="w-full"
                    onClick={() => setCardOpen(true)}
                    disabled={checkout.isPending || usernameInvalid}
                  >
                    <CreditCard className="size-4" aria-hidden />
                    {t('checkout.cardPay')}
                  </Button>
                ) : null}
                {needsTopUp ? (
                  <Button variant="secondary" className="w-full" onClick={() => setTopUpOpen(true)}>
                    <Wallet className="size-4" aria-hidden />
                    {t('checkout.topUp')}
                  </Button>
                ) : null}
              </div>
            )}
          </div>
        )}
      </Sheet>

      {topUpOpen ? (
        <TopUpSheet
          needed={shortfall > 0 ? shortfall : Math.max(0, item.price - (balance ?? 0))}
          balance={balance ?? 0}
          onClose={() => setTopUpOpen(false)}
          onCredited={() => void userInfo.refetch()}
        />
      ) : null}

      {cardOpen ? (
        <CardCheckoutSheet
          input={purchaseInput}
          price={item.price}
          onClose={() => setCardOpen(false)}
          onDone={() => {
            setCardOpen(false)
            onClose()
          }}
        />
      ) : null}
    </>
  )
}
