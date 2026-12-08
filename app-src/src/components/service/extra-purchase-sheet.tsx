import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CalendarClock, CheckCircle2, Gauge, Wallet } from 'lucide-react'
import { useMemo, useState } from 'react'
import { toast } from 'sonner'

import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseAmount } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKeys, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys } from '../../lib/queries'
import { purchaseExtra, type ExtraType } from '../../lib/service-actions'
import { haptic } from '../../lib/telegram'
import type { ExtraOptions, ExtraPurchaseResult } from '../../lib/types'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { SummaryRow } from '../buy/summary-row'

interface ExtraPurchaseSheetProps {
  username: string
  type: ExtraType
  options: ExtraOptions
  onClose: () => void
  onPurchased: (result: ExtraPurchaseResult) => void
}

/** Same rounding as the server's mini_extra_price. */
function discountedPrice(gross: number, discount: number): number {
  if (discount <= 0) return gross
  return Math.max(0, Math.round(gross - (gross * discount) / 100))
}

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
 * Buys extra volume or time for one service. The price preview uses the same
 * formula as the server (unit price x amount, then the account discount); the
 * server remains authoritative and the wallet is only charged once the user
 * confirms.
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
  const offer = options[type]
  const unit = type === 'volume' ? t('service.extraVolumeUnit') : t('service.extraTimeUnit')
  const Icon = type === 'volume' ? Gauge : CalendarClock

  const [amountInput, setAmountInput] = useState(String(Math.max(1, offer.min)))
  const [confirming, setConfirming] = useState(false)

  const amount = parseAmount(amountInput)
  const amountValid =
    amount > 0 && amount >= Math.max(1, offer.min) && (offer.max <= 0 || amount <= offer.max)
  const gross = amountValid ? offer.unit_price * amount : 0
  const price = amountValid ? discountedPrice(gross, options.discount) : 0
  const shortfall = useMemo(() => Math.max(0, price - options.balance), [price, options.balance])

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
      haptic.notification('success')
      toast.success(
        type === 'volume' ? t('service.extraVolumeSuccess') : t('service.extraTimeSuccess'),
      )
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

  const serverShortfall = purchase.isError ? errorShortfall(purchase.error) : null
  const shownShortfall = serverShortfall ?? shortfall
  const title = type === 'volume' ? t('service.extraVolume') : t('service.extraTime')

  return (
    <Sheet
      open
      onClose={onClose}
      canClose={!purchase.isPending}
      title={confirming ? t('service.extraConfirmTitle') : title}
      description={username}
      footer={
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
          {confirming ? (
            <Button
              className="flex-1"
              onClick={() => purchase.mutate()}
              disabled={purchase.isPending || !amountValid || price <= 0}
            >
              {purchase.isPending ? t('service.extraProcessing') : t('service.extraPay')}
            </Button>
          ) : (
            <Button
              className="flex-1"
              onClick={() => setConfirming(true)}
              disabled={!amountValid || price <= 0}
            >
              {t('service.extraContinue')}
            </Button>
          )}
        </div>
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
                unit,
              })}
            </SummaryRow>
            <SummaryRow label={t('service.extraUnitPrice')}>
              <Amount value={offer.unit_price} />
            </SummaryRow>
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
            {shownShortfall > 0 ? (
              <div className="mt-2 flex items-center justify-between gap-3 rounded-xl bg-amber-500/10 p-2.5 text-xs text-amber-700 dark:text-amber-400">
                <span className="flex items-center gap-1.5">
                  <Wallet className="size-3.5 shrink-0" aria-hidden />
                  {t('service.extraShortfall')}
                </span>
                <Amount value={shownShortfall} className="font-semibold" />
              </div>
            ) : null}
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

          {purchase.isSuccess ? (
            <p className="flex items-center justify-center gap-1.5 text-xs text-emerald-600 dark:text-emerald-400">
              <CheckCircle2 className="size-4" aria-hidden />
              {t('service.extraDone')}
            </p>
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
              <Amount value={offer.unit_price} />
              <span className="ms-1 text-xs text-muted-foreground">/ {unit}</span>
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
              {offer.max > 0
                ? t('service.extraRange', {
                    min: formatNumber(Math.max(1, offer.min), lang),
                    max: formatNumber(offer.max, lang),
                  })
                : t('service.extraMinOnly', {
                    min: formatNumber(Math.max(1, offer.min), lang),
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
            {shortfall > 0 ? (
              <div className="mt-2 flex items-center justify-between gap-3 rounded-xl bg-amber-500/10 p-2.5 text-xs text-amber-700 dark:text-amber-400">
                <span className="flex items-center gap-1.5">
                  <Wallet className="size-3.5 shrink-0" aria-hidden />
                  {t('service.extraShortfall')}
                </span>
                <Amount value={shortfall} className="font-semibold" />
              </div>
            ) : null}
          </div>
        </div>
      )}
    </Sheet>
  )
}
