import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  AlertTriangle,
  CheckCircle2,
  Clock,
  Copy,
  CreditCard,
  Send,
  XCircle,
} from 'lucide-react'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { toast } from 'sonner'

import { ApiError } from '../../lib/api'
import { fetchOrderStatus, purchasePlanByCard, type PurchaseInput } from '../../lib/buying'
import { copyText } from '../../lib/clipboard'
import { cardDigits, formatCardNumber } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import {
  clearIdempotencyKey,
  idempotencyAttempt,
  nextIdempotencyAttempt,
  persistentIdempotencyKey,
} from '../../lib/idempotency'
import { purchaseErrorMessage, purchaseErrorTarget } from '../../lib/purchase-error'
import { queryKeys } from '../../lib/queries'
import { closeApp, haptic, onResume, openTelegramLink } from '../../lib/telegram'
import type { CardOrderStatus, CardPurchaseResult, PurchaseResult } from '../../lib/types'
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
  /**
   * A free order is delivered through the server's wallet path and answers
   * with the wallet success shape; the parent takes over with its normal
   * success state.
   */
  onPurchased: (result: PurchaseResult) => void
}

/** A create request that hangs must not trap the sheet forever. */
const CREATE_TIMEOUT_MS = Number(import.meta.env.VITE_CARD_CREATE_TIMEOUT_MS) || 30_000
/** Return-from-bot events (activated + visibilitychange + focus) debounce. */
const RESUME_CHECK_DEBOUNCE_MS = 1500
const CLOSED_PAYMENT_STATUSES = ['reject', 'rejected', 'expire']

type OrderPhase = 'idle' | 'pending' | 'delivered' | 'rejected' | 'held' | 'closed'

function isAbortError(error: unknown): boolean {
  return (error as Error | null)?.name === 'AbortError'
}

/**
 * One normalized phase for a card order. `held` is a paid payment whose
 * invoice is still open (admin review / held_limit), `closed` is an invoice
 * that left its open state without delivering the service.
 */
function orderPhase(status: CardOrderStatus | null): OrderPhase {
  if (!status) return 'idle'
  const payment = (status.payment_status ?? '').toLowerCase()
  const invoice = (status.invoice_status ?? '').toLowerCase()
  if (status.delivered) return 'delivered'
  if (status.refunded || CLOSED_PAYMENT_STATUSES.includes(payment)) return 'rejected'
  // Paid but not delivered: the admin has the money and the order is still
  // open (or the invoice is active without a username yet) -> review.
  if (payment === 'paid' && (invoice === '' || invoice === 'unpaid' || invoice === 'active')) {
    return 'held'
  }
  if (invoice !== '' && invoice !== 'unpaid' && invoice !== 'active') return 'closed'
  return 'pending'
}

/** Business messages of the card order creation get dictionary text. */
function cardErrorMessage(error: unknown, t: TFunction): string {
  if (isAbortError(error)) {
    return t('checkout.cardTimeout')
  }
  if (error instanceof ApiError) {
    if (error.message === 'Card-to-card payment is not available right now') {
      return t('checkout.cardUnavailable')
    }
    if (error.message === 'order_not_found' || error.message === 'order_id_invalid') {
      return t('checkout.cardNotConfirmed')
    }
  }
  // Same mapping as the wallet checkout for terms/channel/feature/403/5xx.
  return purchaseErrorMessage(error, t)
}

/**
 * Card-to-card payment for one checkout. The order is created through the
 * same purchase API as a wallet purchase but with pay_method=card: the wallet
 * is untouched, the invoice stays unpaid and the service is delivered only
 * after an admin confirms the receipt in the bot.
 */
export function CardCheckoutSheet({
  input,
  price,
  onClose,
  onDone,
  onPurchased,
}: CardCheckoutSheetProps) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const navigate = useNavigate()
  const [result, setResult] = useState<CardPurchaseResult | null>(null)
  const [status, setStatus] = useState<CardOrderStatus | null>(null)
  const [statusMessage, setStatusMessage] = useState<string | null>(null)
  const [checking, setChecking] = useState(false)
  // Synchronous in-flight guard: resume events fire together, before a state
  // update could hide the button, so `checking` alone is a stale closure.
  const checkingRef = useRef(false)
  const createAbort = useRef<AbortController | null>(null)

  // The attempt index is persisted per intent: a remount replays the same
  // idempotency key instead of falling back to the first attempt.
  const baseIntent = useMemo(() => JSON.stringify(input), [input])
  const [attempt, setAttempt] = useState(() => idempotencyAttempt('checkout-card', baseIntent))
  useEffect(() => {
    setAttempt(idempotencyAttempt('checkout-card', baseIntent))
  }, [baseIntent])
  const intent = useMemo(() => JSON.stringify({ ...input, attempt }), [input, attempt])

  const create = useMutation({
    mutationFn: async () => {
      const controller = new AbortController()
      createAbort.current = controller
      const timer = setTimeout(() => controller.abort(), CREATE_TIMEOUT_MS)
      try {
        return await purchasePlanByCard(
          input,
          persistentIdempotencyKey('checkout-card', intent),
          controller.signal,
        )
      } finally {
        clearTimeout(timer)
        if (createAbort.current === controller) createAbort.current = null
      }
    },
    onSuccess: (data) => {
      if (data.kind === 'wallet') {
        // Free order delivered through the wallet path: the parent shows the
        // normal success state instead of card details that do not exist.
        clearIdempotencyKey('checkout-card', intent)
        haptic.notification('success')
        onPurchased(data.purchase)
        return
      }
      // Keep the key while the order is pending: reopening the sheet replays
      // this same order instead of creating a second unpaid invoice. The key
      // is dropped once the payment is confirmed, rejected or replaced.
      haptic.notification('success')
      setResult(data.card)
      setStatus(null)
      setStatusMessage(null)
      // The backend armed the receipt step and already sent the card guide to
      // the chat: point the user there, then leave the mini app. In a browser
      // or an old client close() is unavailable: open the bot chat directly
      // when the server gave a link, otherwise keep the sheet instructions.
      toast.success(t('checkout.cardOrderCreated'))
      if (closeApp()) return
      if (data.card.receipt_url) openTelegramLink(data.card.receipt_url)
    },
    onError: () => {
      haptic.notification('error')
    },
  })

  // Navigating away while the request is in flight aborts it.
  useEffect(() => () => createAbort.current?.abort(), [])

  const checkStatus = useCallback(async () => {
    if (!result || checkingRef.current) return
    checkingRef.current = true
    setChecking(true)
    setStatusMessage(null)
    try {
      const data = await fetchOrderStatus(result.order_id)
      setStatus(data)
      const phase = orderPhase(data)
      if (phase === 'delivered') {
        clearIdempotencyKey('checkout-card', intent)
        haptic.notification('success')
        void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
        void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      } else if (phase === 'rejected' || phase === 'closed') {
        clearIdempotencyKey('checkout-card', intent)
        haptic.notification('error')
      } else if (phase === 'pending') {
        setStatusMessage(t('checkout.cardNotConfirmed'))
      }
    } catch (error) {
      setStatusMessage(cardErrorMessage(error, t))
    } finally {
      checkingRef.current = false
      setChecking(false)
    }
  }, [result, intent, queryClient, t])

  const phase = orderPhase(status)
  const settled = phase === 'delivered' || phase === 'rejected' || phase === 'closed'
  const cardActionsDisabled =
    phase === 'delivered' || phase === 'rejected' || phase === 'closed' || phase === 'held'

  // Returning from the bot chat (where the receipt was sent) re-checks, but
  // never after a settled state. A short debounce absorbs the burst of
  // activated + visibilitychange + focus events.
  useEffect(() => {
    if (!result || settled) return
    let lastCheck = 0
    return onResume(() => {
      if (document.visibilityState !== 'visible') return
      const now = Date.now()
      if (now - lastCheck < RESUME_CHECK_DEBOUNCE_MS) return
      lastCheck = now
      void checkStatus()
    })
  }, [result, settled, checkStatus])

  const copyValue = useCallback(
    async (value: string) => {
      if (!value) return
      const ok = await copyText(value)
      if (ok) toast.success(t('common.copied'))
      else toast.error(t('service.copyFailed'))
    },
    [t],
  )

  const startNewPayment = useCallback(() => {
    clearIdempotencyKey('checkout-card', intent)
    setResult(null)
    setStatus(null)
    setStatusMessage(null)
    setAttempt(nextIdempotencyAttempt('checkout-card', baseIntent))
  }, [intent, baseIntent])

  const finish = onDone ?? onClose
  const createErrorTarget = create.isError ? purchaseErrorTarget(create.error) : null

  return (
    <Sheet
      open
      onClose={phase === 'delivered' ? finish : onClose}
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
              className="space-y-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs leading-5 text-destructive"
            >
              <div className="flex items-start gap-2">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                <p>{cardErrorMessage(create.error, t)}</p>
              </div>
              {createErrorTarget ? (
                <Link
                  to="/account"
                  onClick={onClose}
                  className="inline-flex min-h-11 items-center gap-1 rounded-lg border border-destructive/30 px-2 py-1 font-medium underline-offset-2 hover:underline"
                >
                  {createErrorTarget === 'terms'
                    ? t('checkout.openAccount')
                    : t('checkout.joinChannels')}
                </Link>
              ) : null}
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
                  disabled={cardActionsDisabled}
                  onClick={() => void copyValue(cardDigits(result.card_number))}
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
                    disabled={cardActionsDisabled}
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
                disabled={cardActionsDisabled}
              >
                <Send className="size-4" aria-hidden />
                {t('checkout.cardSendReceipt')}
              </Button>
            ) : null}
          </div>

          <div className="space-y-2 rounded-2xl border border-border p-3">
            <div className="flex items-center gap-2 text-sm font-medium">
              {phase === 'delivered' ? (
                <CheckCircle2 className="size-4 text-success-foreground" aria-hidden />
              ) : phase === 'rejected' || phase === 'closed' ? (
                <XCircle className="size-4 text-destructive" aria-hidden />
              ) : phase === 'held' ? (
                <AlertTriangle className="size-4 text-warning" aria-hidden />
              ) : (
                <Clock className="size-4 text-brand" aria-hidden />
              )}
              {phase === 'delivered'
                ? t('checkout.cardConfirmedTitle')
                : phase === 'rejected' || phase === 'closed'
                  ? t('checkout.cardRejectedTitle')
                  : phase === 'held'
                    ? t('checkout.cardHeldTitle')
                    : t('checkout.cardPendingTitle')}
            </div>

            {phase === 'delivered' ? (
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
            ) : phase === 'rejected' || phase === 'closed' ? (
              <>
                <p className="text-xs leading-5 text-muted-foreground">
                  {phase === 'closed'
                    ? t('checkout.cardClosedDesc')
                    : t('checkout.cardRejectedDesc')}
                </p>
                <Button
                  variant="outline"
                  size="sm"
                  className="w-full"
                  onClick={startNewPayment}
                >
                  {t('checkout.cardNewPayment')}
                </Button>
              </>
            ) : phase === 'held' ? (
              <>
                <p className="text-xs leading-5 text-muted-foreground">
                  {t('checkout.cardHeldDesc')}
                </p>
                <div className="grid gap-2">
                  <Button
                    variant="outline"
                    size="sm"
                    className="w-full"
                    onClick={() => void checkStatus()}
                    disabled={checking}
                  >
                    {checking ? t('checkout.cardChecking') : t('checkout.cardCheckStatus')}
                  </Button>
                  <Button variant="outline" size="sm" className="w-full" onClick={startNewPayment}>
                    {t('checkout.cardNewPayment')}
                  </Button>
                  <Button
                    variant="ghost"
                    size="sm"
                    className="w-full"
                    onClick={() => navigate('/support')}
                  >
                    {t('checkout.contactSupport')}
                  </Button>
                </div>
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

          {phase === 'delivered' ? (
            <Button className="w-full" onClick={finish}>
              {t('common.done')}
            </Button>
          ) : null}
        </div>
      )}
    </Sheet>
  )
}
