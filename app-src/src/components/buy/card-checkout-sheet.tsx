import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CheckCircle2, Clock, Copy, CreditCard, Send, XCircle } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { toast } from 'sonner'

import { ApiError } from '../../lib/api'
import { fetchOrderStatus, purchasePlanByCard, type PurchaseInput } from '../../lib/buying'
import { copyText } from '../../lib/clipboard'
import { apiErrorMessage } from '../../lib/error-message'
import { formatCardNumber } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKeys, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys } from '../../lib/queries'
import { haptic, onResume, openTelegramLink } from '../../lib/telegram'
import type { CardOrderStatus, CardPurchaseResult } from '../../lib/types'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Sheet } from '../ui/sheet'
import { SummaryRow } from './summary-row'

interface CardCheckoutSheetProps {
  /** Validated order fields; the server re-checks everything. */
  input: PurchaseInput
  /** Display price shown before the server creates the order. */
  price: number
  onClose: () => void
  /** Called from the final Done button; defaults to onClose. */
  onDone?: () => void
}

/** Business messages of the card order creation get dictionary text. */
function cardErrorMessage(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'Card-to-card payment is not available right now') {
      return t('checkout.cardUnavailable')
    }
    if (error.message === 'order_not_found' || error.message === 'order_id_invalid') {
      return t('checkout.cardNotConfirmed')
    }
  }
  return apiErrorMessage(error, t)
}

const CLOSED_PAYMENT_STATUSES = ['reject', 'rejected', 'expire']

/**
 * Card-to-card payment for one checkout. The order is created through the
 * same purchase API as a wallet purchase but with pay_method=card: the wallet
 * is untouched, the invoice stays unpaid and the service is delivered only
 * after an admin confirms the receipt in the bot.
 */
export function CardCheckoutSheet({ input, price, onClose, onDone }: CardCheckoutSheetProps) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [result, setResult] = useState<CardPurchaseResult | null>(null)
  const [status, setStatus] = useState<CardOrderStatus | null>(null)
  const [statusMessage, setStatusMessage] = useState<string | null>(null)
  const [checking, setChecking] = useState(false)
  // A new attempt is a new payment intent and gets its own idempotency key.
  const [attempt, setAttempt] = useState(0)

  const intent = useMemo(() => JSON.stringify({ ...input, attempt }), [input, attempt])

  const create = useMutation({
    mutationFn: () => purchasePlanByCard(input, persistentIdempotencyKey('checkout-card', intent)),
    onSuccess: (data) => {
      // Keep the key while the order is pending: reopening the sheet replays
      // this same order instead of creating a second unpaid invoice. The key
      // is dropped once the payment is confirmed, rejected or replaced.
      haptic.notification('success')
      setResult(data)
      setStatus(null)
      setStatusMessage(null)
    },
    onError: () => {
      haptic.notification('error')
    },
  })

  const checkStatus = useCallback(async () => {
    if (!result || checking) return
    setChecking(true)
    setStatusMessage(null)
    try {
      const data = await fetchOrderStatus(result.order_id)
      setStatus(data)
      const paymentStatus = data.payment_status.toLowerCase()
      if (data.delivered) {
        clearIdempotencyKeys('checkout-card')
        haptic.notification('success')
        void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
        void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      } else if (data.refunded || CLOSED_PAYMENT_STATUSES.includes(paymentStatus)) {
        clearIdempotencyKeys('checkout-card')
        haptic.notification('error')
      } else {
        setStatusMessage(t('checkout.cardNotConfirmed'))
      }
    } catch (error) {
      setStatusMessage(cardErrorMessage(error, t))
    } finally {
      setChecking(false)
    }
  }, [result, checking, queryClient, t])

  // Returning from the bot chat (where the receipt was sent) re-checks, but
  // never after a terminal state.
  useEffect(() => {
    if (!result) return
    const terminal =
      status &&
      (status.delivered ||
        status.refunded ||
        CLOSED_PAYMENT_STATUSES.includes(status.payment_status.toLowerCase()))
    if (terminal) return
    return onResume(() => {
      if (document.visibilityState === 'visible') void checkStatus()
    })
  }, [result, status, checkStatus])

  const copyValue = useCallback(
    async (value: string) => {
      if (!value) return
      const ok = await copyText(value)
      if (ok) toast.success(t('common.copied'))
      else toast.error(t('service.copyFailed'))
    },
    [t],
  )

  const paymentStatus = (status?.payment_status ?? '').toLowerCase()
  const rejected = Boolean(
    status && (status.refunded || CLOSED_PAYMENT_STATUSES.includes(paymentStatus)),
  )
  const delivered = Boolean(status?.delivered)

  return (
    <Sheet
      open
      onClose={onClose}
      canClose={!create.isPending}
      title={t('checkout.cardTitle')}
      className="z-[60]"
    >
      {!result ? (
        <div className="space-y-4">
          <div className="rounded-2xl border border-border bg-background/60 p-3">
            <SummaryRow label={t('checkout.cardAmount')} strong>
              <Amount value={price} />
            </SummaryRow>
            <p className="mt-1 text-[11px] leading-5 text-muted-foreground">
              {t('checkout.cardBeforeCreate')}
            </p>
          </div>

          {create.isError ? (
            <div
              role="alert"
              className="rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs leading-5 text-destructive"
            >
              {cardErrorMessage(create.error, t)}
            </div>
          ) : null}

          <Button
            className="w-full"
            size="lg"
            onClick={() => create.mutate()}
            disabled={create.isPending}
          >
            <CreditCard className="size-4" aria-hidden />
            {create.isPending ? t('checkout.cardCreating') : t('checkout.cardContinue')}
          </Button>
        </div>
      ) : (
        <div className="space-y-4">
          <div className="space-y-3 rounded-2xl border border-border bg-background/60 p-3">
            <SummaryRow label={t('checkout.cardAmount')} strong>
              <Amount value={Number(result.amount)} />
            </SummaryRow>
            <div>
              <p className="text-[11px] text-muted-foreground">{t('checkout.cardNumber')}</p>
              <div className="flex items-center gap-1">
                <bdi dir="ltr" className="font-mono text-base font-semibold tracking-wide">
                  {formatCardNumber(result.card_number)}
                </bdi>
                <Button
                  variant="ghost"
                  size="icon"
                  aria-label={t('common.copy')}
                  onClick={() => void copyValue(result.card_number.replace(/\D/g, ''))}
                >
                  <Copy className="size-4" aria-hidden />
                </Button>
              </div>
            </div>
            {result.card_name ? (
              <div>
                <p className="text-[11px] text-muted-foreground">{t('checkout.cardHolder')}</p>
                <div className="flex items-center gap-1">
                  <p className="text-sm font-medium">{result.card_name}</p>
                  <Button
                    variant="ghost"
                    size="icon"
                    aria-label={t('checkout.cardCopyHolder')}
                    onClick={() => void copyValue(result.card_name)}
                  >
                    <Copy className="size-4" aria-hidden />
                  </Button>
                </div>
              </div>
            ) : null}
            {result.receipt_url ? (
              <Button
                className="w-full"
                onClick={() => openTelegramLink(result.receipt_url)}
                disabled={delivered}
              >
                <Send className="size-4" aria-hidden />
                {t('checkout.cardSendReceipt')}
              </Button>
            ) : null}
          </div>

          <div className="space-y-2 rounded-2xl border border-border p-3">
            <div className="flex items-center gap-2 text-sm font-medium">
              {delivered ? (
                <CheckCircle2 className="size-4 text-emerald-500" aria-hidden />
              ) : rejected ? (
                <XCircle className="size-4 text-destructive" aria-hidden />
              ) : (
                <Clock className="size-4 text-primary" aria-hidden />
              )}
              {delivered
                ? t('checkout.cardConfirmedTitle')
                : rejected
                  ? t('checkout.cardRejectedTitle')
                  : t('checkout.cardPendingTitle')}
            </div>

            {delivered ? (
              <>
                <p className="text-xs leading-5 text-muted-foreground">
                  {t('checkout.cardConfirmedDesc')}
                </p>
                {status?.username ? (
                  <SummaryRow label={t('checkout.username')}>
                    <bdi dir="ltr" className="font-mono">
                      {status.username}
                    </bdi>
                  </SummaryRow>
                ) : null}
              </>
            ) : rejected ? (
              <>
                <p className="text-xs leading-5 text-muted-foreground">
                  {t('checkout.cardRejectedDesc')}
                </p>
                <Button
                  variant="outline"
                  size="sm"
                  className="w-full"
                  onClick={() => {
                    clearIdempotencyKeys('checkout-card')
                    setResult(null)
                    setStatus(null)
                    setStatusMessage(null)
                    setAttempt((value) => value + 1)
                  }}
                >
                  {t('checkout.cardNewPayment')}
                </Button>
              </>
            ) : (
              <>
                <p className="text-xs leading-5 text-muted-foreground">
                  {statusMessage ?? t('checkout.cardPendingDesc')}
                </p>
                <Button
                  variant="outline"
                  size="sm"
                  className="w-full"
                  onClick={() => void checkStatus()}
                  disabled={checking}
                >
                  {checking ? t('checkout.cardChecking') : t('checkout.cardCheckStatus')}
                </Button>
              </>
            )}
          </div>

          {delivered ? (
            <Button className="w-full" onClick={onDone ?? onClose}>
              {t('common.done')}
            </Button>
          ) : null}
        </div>
      )}
    </Sheet>
  )
}
