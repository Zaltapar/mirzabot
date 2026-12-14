import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CalendarClock, Gauge, Wallet } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKeys, persistentIdempotencyKey } from '../../lib/idempotency'
import { discountedPrice, extraPrice } from '../../lib/pricing'
import { queryKeys, useUserInfo } from '../../lib/queries'
import { purchaseExtra, type ExtraType } from '../../lib/service-actions'
import { haptic, isTelegram } from '../../lib/telegram'
import { useMainButton } from '../../lib/use-telegram'
import type { ExtraOptions, ExtraPurchaseResult } from '../../lib/types'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { SummaryRow } from '../buy/summary-row'
import { TopUpSheet } from '../buy/top-up-sheet'

interface ExtraPurchaseSheetProps {
  username: string
  type: ExtraType
  options: ExtraOptions
  onClose: () => void
  onPurchased: (result: ExtraPurchaseResult) => void
}

/** Hard cap enforced by mini_extra_purchase in api/miniapp.php. */
const EXTRA_HARD_MAX = 10_000

/** The API reports a short wallet as insufficient_balance with the gap. */
function errorShortfall(error: unknown): number | null {
  if (!(error instanceof ApiError)) return null
  const payload = error.payload as { obj?: { shortfall?: unknown } } | undefined
  const value = payload?.obj?.shortfall
  const numeric = typeof value === 'number' ? value : Number(value)
  return Number.isFinite(numeric) && numeric > 0 ? numeric : null
}

function extraErrorMessage(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    switch (error.message) {
      case 'insufficient_balance':
        return t('service.extraInsufficient')
      case 'extra_purchase_failed':
        return t('service.extraFailed')
      case 'extra_unavailable':
        return t('service.extraUnavailable')
      case 'Service is not in a purchasable state':
        return t('service.extraNotPurchasable')
      case 'amount_out_of_range':
        return t('service.extraInvalidAmount')
    }
  }
  return apiErrorMessage(error, t)
}

/**
 * Buys extra volume or time for one service. The price preview applies the
 * same steps as the server (sale, then account discount); the server remains
 * authoritative and the wallet is only charged once the user confirms.
 */
export function ExtraPurchaseSheet({
  username,
  type,
  options,
  onClose,
  onPurchased,
}: ExtraPurchaseSheetProps) {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const userInfo = useUserInfo(true)
  const offer = options[type]
  const isTime = type === 'time'
  // Generic unit for labels/ranges; the per-unit hint is always singular.
  const unit = isTime ? t('service.extraTimeUnit') : t('service.extraVolumeUnit')
  const perUnit = isTime ? t('service.extraTimeUnitOne') : t('service.extraVolumeUnit')
  const Icon = type === 'volume' ? Gauge : CalendarClock

  const inTelegram = isTelegram()
  const [amountInput, setAmountInput] = useState(String(Math.max(1, offer.min)))
  const [confirming, setConfirming] = useState(false)
  const [topUpOpen, setTopUpOpen] = useState(false)

  const min = Math.max(1, offer.min)
  // A panel max of 0 means "no panel limit"; the API still caps at 10,000.
  const max = offer.max > 0 ? Math.min(offer.max, EXTRA_HARD_MAX) : EXTRA_HARD_MAX
  const parsedAmount = parseIntegerInput(amountInput)
  const amount = parsedAmount ?? 0
  const amountValid = parsedAmount !== null && parsedAmount >= min && parsedAmount <= max
  const unitAfterSale = discountedPrice(offer.unit_price, options.sale)
  const price = amountValid
    ? extraPrice(offer.unit_price, amount, options.sale, options.discount)
    : 0
  // n2 agents may overdraw against their maxbuyagent credit line, so a local
  // shortfall is not proof the server would refuse: stay quiet for them and
  // let the server's insufficient_balance reply report the real gap.
  const creditMayCover = userInfo.data?.agent === 'n2'
  const shortfall = creditMayCover ? 0 : Math.max(0, price - options.balance)
  const amountUnit = isTime && amount === 1 ? t('service.extraTimeUnitOne') : unit

  const purchase = useMutation({
    mutationFn: () => {
      const intent = JSON.stringify({ username, type, amount })
      return purchaseExtra(
        { username, type, amount },
        persistentIdempotencyKey('extra', intent),
      )
    },
    onSuccess: (result) => {
      clearIdempotencyKeys('extra')
      const bookkeepingFailed =
        result.bookkeeping === false || result.warning === 'bookkeeping_failed'
      if (bookkeepingFailed) {
        haptic.notification('warning')
        toast.warning(t('service.extraBookkeepingWarning'), {
          description: t('service.extraBookkeepingOrder', {
            username,
            amount: formatNumber(result.amount, lang),
            unit: isTime && result.amount === 1 ? t('service.extraTimeUnitOne') : unit,
            price: formatNumber(result.price, lang),
          }),
          duration: 10_000,
        })
      } else {
        haptic.notification('success')
        toast.success(
          type === 'volume' ? t('service.extraVolumeSuccess') : t('service.extraTimeSuccess'),
        )
      }
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.extraOptions(username) })
      onPurchased(result)
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(extraErrorMessage(error, t))
    },
  })

  useMainButton(
    topUpOpen
      ? null
      : confirming
        ? {
            text: purchase.isPending ? t('service.extraProcessing') : t('service.extraPay'),
            enabled: amountValid && !purchase.isPending,
            progress: purchase.isPending,
            onClick: () => purchase.mutate(),
          }
        : {
            text: t('service.extraContinue'),
            enabled: amountValid,
            progress: false,
            onClick: () => setConfirming(true),
          },
  )

  const serverShortfall = purchase.isError ? errorShortfall(purchase.error) : null
  const shownShortfall = serverShortfall ?? shortfall
  const title = type === 'volume' ? t('service.extraVolume') : t('service.extraTime')

  const shortfallBanner =
    shownShortfall > 0 ? (
      <div className="mt-2 flex items-center justify-between gap-3 rounded-xl border border-warning/30 bg-warning/10 p-2.5 text-xs text-warning-foreground">
        <span className="flex items-center gap-1.5">
          <Wallet className="size-3.5 shrink-0" aria-hidden />
          {t('service.extraShortfall')}
        </span>
        <span className="flex items-center gap-2">
          <Amount value={shownShortfall} className="font-semibold" />
          <button
            type="button"
            onClick={() => setTopUpOpen(true)}
            disabled={purchase.isPending}
            className="inline-flex min-h-11 items-center rounded-lg border border-current/30 px-2 py-0.5 text-[11px] font-medium transition-opacity hover:opacity-80 disabled:opacity-50"
          >
            {t('checkout.topUp')}
          </button>
        </span>
      </div>
    ) : null

  return (
    <>
      <Sheet
        open
        onClose={onClose}
        canClose={!purchase.isPending}
        title={confirming ? t('service.extraConfirmTitle') : title}
        description={username}
        footer={
          !inTelegram || confirming ? (
            <div className="flex gap-2">
              {confirming ? (
                <Button
                  variant="outline"
                  className="flex-1"
                  onClick={() => setConfirming(false)}
                  disabled={purchase.isPending}
                >
                  {t('common.back')}
                </Button>
              ) : null}
              {!inTelegram ? (
                confirming ? (
                  <Button
                    className="flex-1"
                    onClick={() => purchase.mutate()}
                    disabled={purchase.isPending || !amountValid}
                  >
                    {purchase.isPending ? t('service.extraProcessing') : t('service.extraPay')}
                  </Button>
                ) : (
                  <Button
                    className="flex-1"
                    onClick={() => setConfirming(true)}
                    disabled={!amountValid}
                  >
                    {t('service.extraContinue')}
                  </Button>
                )
              ) : null}
            </div>
          ) : undefined
        }
      >
        {confirming ? (
          <div className="space-y-4">
            <div className="rounded-2xl border border-border bg-background/60 p-3">
              <SummaryRow label={t('service.extraService')}>
                <bdi dir="ltr" className="font-mono">
                  {username}
                </bdi>
              </SummaryRow>
              <SummaryRow label={t('service.extraAmount')}>
                {t('service.extraAmountValue', {
                  amount: formatNumber(amount, lang),
                  unit: amountUnit,
                })}
              </SummaryRow>
              <SummaryRow label={t('service.extraUnitPrice')}>
                <Amount value={unitAfterSale} />
              </SummaryRow>
              {options.sale > 0 ? (
                <SummaryRow label={t('service.extraSaleLabel')}>
                  {t('service.extraSale', { percent: formatNumber(options.sale, lang) })}
                </SummaryRow>
              ) : null}
              {options.discount > 0 ? (
                <SummaryRow label={t('service.extraDiscountLabel')}>
                  {t('service.extraDiscount', { percent: formatNumber(options.discount, lang) })}
                </SummaryRow>
              ) : null}
              <div className="mt-1 border-t border-border pt-1">
                <SummaryRow label={t('service.extraPrice')} strong>
                  <Amount value={price} />
                </SummaryRow>
              </div>
            </div>

            <div className="rounded-2xl border border-border bg-background/60 p-3">
              <SummaryRow label={t('service.extraBalance')}>
                <Amount value={options.balance} />
              </SummaryRow>
              {shortfallBanner}
            </div>

            {purchase.isError ? (
              <div
                role="alert"
                className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs text-destructive"
              >
                <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                <p className="leading-5">{extraErrorMessage(purchase.error, t)}</p>
              </div>
            ) : null}
          </div>
        ) : (
          <div className="space-y-4">
            <div className="flex items-center justify-between gap-3 rounded-xl bg-muted/60 px-3 py-2 text-sm">
              <span className="flex items-center gap-2 text-muted-foreground">
                <Icon className="size-4 shrink-0" aria-hidden />
                {t('service.extraUnitPrice')}
              </span>
              <span className="min-w-0 text-end">
                <Amount value={unitAfterSale} />
                <span className="ms-1 text-xs text-muted-foreground">/ {perUnit}</span>
              </span>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="extra-amount">
                {t('service.extraAmount')} ({unit})
              </Label>
              <Input
                id="extra-amount"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={amountInput}
                onChange={(event) => {
                  setAmountInput(event.target.value)
                  if (purchase.isError) purchase.reset()
                }}
                aria-invalid={amountInput !== '' && !amountValid}
                disabled={purchase.isPending}
              />
              <p className="text-[11px] text-muted-foreground">
                {t('service.extraRange', {
                  min: formatNumber(min, lang),
                  max: formatNumber(max, lang),
                })}
              </p>
              {amountInput !== '' && !amountValid ? (
                <p className="text-[11px] text-destructive">{t('service.extraInvalidAmount')}</p>
              ) : null}
            </div>

            <div className="rounded-2xl border border-border bg-background/60 p-3">
              <SummaryRow label={t('service.extraPrice')}>
                <Amount value={price} />
              </SummaryRow>
              {options.sale > 0 ? (
                <p className="text-[11px] leading-5 text-muted-foreground">
                  {t('service.extraSale', { percent: formatNumber(options.sale, lang) })}
                </p>
              ) : null}
              {options.discount > 0 ? (
                <p className="text-[11px] leading-5 text-muted-foreground">
                  {t('service.extraDiscount', { percent: formatNumber(options.discount, lang) })}
                </p>
              ) : null}
              <div className="mt-1 border-t border-border pt-1">
                <SummaryRow label={t('service.extraBalance')}>
                  <Amount value={options.balance} />
                </SummaryRow>
              </div>
              {shortfallBanner}
            </div>
          </div>
        )}
      </Sheet>

      {topUpOpen ? (
        <TopUpSheet
          needed={shownShortfall > 0 ? shownShortfall : Math.max(0, price - options.balance)}
          balance={options.balance}
          onClose={() => setTopUpOpen(false)}
          onCredited={() => {
            // A topped-up wallet invalidates the last server shortfall/error.
            purchase.reset()
            void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
            void queryClient.invalidateQueries({ queryKey: queryKeys.extraOptions(username) })
          }}
        />
      ) : null}
    </>
  )
}
