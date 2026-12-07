import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, CreditCard, Wallet } from 'lucide-react'
import { useState } from 'react'
import { useNavigate } from 'react-router'

import { ApiError } from '../../lib/api'
import { newIdempotencyKey, purchasePlan } from '../../lib/buying'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TFunction } from '../../lib/i18n'
import { durationLabel, trafficLabel } from '../../lib/plan-text'
import { queryKeys, useUserInfo } from '../../lib/queries'
import { useSession } from '../../lib/session'
import { haptic, isTelegram } from '../../lib/telegram'
import type { Country, Plan, PurchaseResult } from '../../lib/types'
import { useBackButton, useMainButton } from '../../lib/use-telegram'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { Skeleton } from '../ui/skeleton'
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

/**
 * Checkout sheet for one selected plan. Success is only shown after the
 * purchase API confirms; a shortfall opens the wallet top-up sheet.
 */
export function CheckoutSheet({ item, onClose }: { item: CheckoutItem; onClose: () => void }) {
  const { t, lang } = useI18n()
  const session = useSession()
  const userInfo = useUserInfo(session.status === 'ready')
  const queryClient = useQueryClient()
  const navigate = useNavigate()

  const [customUsername, setCustomUsername] = useState('')
  const [note, setNote] = useState('')
  const [topUpOpen, setTopUpOpen] = useState(false)
  const [success, setSuccess] = useState<PurchaseResult | null>(null)
  // One key per checkout attempt: retries replay instead of buying twice.
  const [purchaseKey] = useState(() => newIdempotencyKey())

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

  const purchase = useMutation({
    mutationFn: () =>
      purchasePlan(
        {
          countryId: item.country.id,
          serviceId: item.product?.id,
          customService: item.custom,
          customUsername:
            item.country.is_username && trimmedUsername ? trimmedUsername : undefined,
          customNote: item.country.is_note && note.trim() ? note.trim() : undefined,
        },
        purchaseKey,
      ),
    onSuccess: (result) => {
      setSuccess(result)
      haptic.notification('success')
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
    },
    onError: () => {
      haptic.notification('error')
      void userInfo.refetch()
    },
  })

  useBackButton(() => {
    if (topUpOpen) setTopUpOpen(false)
    else onClose()
  })

  const primaryAction = () => {
    if (purchase.isPending) return
    if (needsTopUp) {
      setTopUpOpen(true)
      return
    }
    purchase.mutate()
  }

  const primaryDisabled = purchase.isPending || usernameInvalid || balanceUnavailable

  useMainButton(
    !success && !topUpOpen
      ? {
          text: needsTopUp ? t('checkout.topUp') : t('checkout.pay'),
          enabled: !primaryDisabled,
          progress: purchase.isPending,
          onClick: primaryAction,
        }
      : null,
  )

  return (
    <>
      <Sheet
        open
        onClose={onClose}
        title={success ? t('checkout.successTitle') : t('checkout.title')}
        description={item.title}
      >
        {success ? (
          <div className="space-y-4 text-center">
            <span className="mx-auto flex size-14 items-center justify-center rounded-full bg-emerald-500/10 text-emerald-500">
              <CheckCircle2 className="size-8" aria-hidden />
            </span>
            <div>
              <p className="text-lg font-bold">{t('checkout.successTitle')}</p>
              <p className="mt-1 text-sm leading-6 text-muted-foreground">
                {t('checkout.successDesc')}
              </p>
            </div>
            <div className="rounded-2xl border border-border bg-background/60 p-3 text-start">
              <SummaryRow label={t('checkout.username')}>
                <bdi dir="ltr" className="font-mono">
                  {success.service.username}
                </bdi>
              </SummaryRow>
              <SummaryRow label={t('checkout.orderId')}>
                <bdi dir="ltr" className="font-mono text-xs">
                  {success.order_id}
                </bdi>
              </SummaryRow>
            </div>
            <div className="grid gap-2">
              <Button
                onClick={() => {
                  const target = `/services/${encodeURIComponent(success.service.username)}`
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
          <div className="space-y-4">
            <div className="rounded-2xl border border-border bg-background/60 p-3">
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

            {item.country.is_username ? (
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

            {item.country.is_note ? (
              <div className="space-y-1.5">
                <Label htmlFor="checkout-note">{t('checkout.note')}</Label>
                <Textarea
                  id="checkout-note"
                  value={note}
                  onChange={(event) => setNote(event.target.value)}
                  placeholder={t('checkout.notePlaceholder')}
                  maxLength={300}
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

            {purchase.isError ? (
              <div
                role="alert"
                className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs text-destructive"
              >
                <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                <p className="leading-5">{purchaseErrorMessage(purchase.error, t)}</p>
              </div>
            ) : null}

            {!inTelegram ? (
              <Button
                className="w-full"
                size="lg"
                onClick={primaryAction}
                disabled={primaryDisabled}
              >
                {purchase.isPending
                  ? t('checkout.processing')
                  : needsTopUp
                    ? t('checkout.topUp')
                    : t('checkout.pay')}
              </Button>
            ) : needsTopUp ? (
              <Button variant="secondary" className="w-full" onClick={() => setTopUpOpen(true)}>
                <Wallet className="size-4" aria-hidden />
                {t('checkout.topUp')}
              </Button>
            ) : null}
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
    </>
  )
}
