import {
  CheckCircle2,
  Clock,
  Copy,
  CreditCard,
  Globe2,
  Send,
  Wallet,
} from 'lucide-react'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'

import { ApiError, action } from '../../lib/api'
import { DEFAULT_MIN_TOPUP, topUpWallet } from '../../lib/buying'
import { copyText } from '../../lib/clipboard'
import { apiErrorMessage } from '../../lib/error-message'
import { clearIdempotencyKeys, persistentIdempotencyKey } from '../../lib/idempotency'
import { rememberBotLink } from '../../lib/bot-link'
import { cardDigits, formatCardNumber, formatToman, parseAmount } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { queryKeys } from '../../lib/queries'
import { closeApp, haptic, onResume, openPaymentUrl, openTelegramLink } from '../../lib/telegram'
import type {
  PaymentHistoryItem,
  TopUpMethod,
  UserInfo,
  WalletTopUpResult,
} from '../../lib/types'
import { isPaymentPaid, isPaymentRefunded } from '../../lib/wallet'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { cn } from '../../lib/cn'

interface TopUpSheetProps {
  /** Outstanding amount (price - balance), always > 0 when opened. */
  needed: number
  balance: number
  onClose: () => void
  onCredited?: () => void
}

const METHODS: Array<{
  key: TopUpMethod
  label: TranslationKey
  description: TranslationKey
  icon: typeof CreditCard
}> = [
  { key: 'cart_to_offline', label: 'topup.methodCard', description: 'topup.methodCardDesc', icon: CreditCard },
  { key: 'zarinpal', label: 'topup.methodZarinpal', description: 'topup.methodZarinpalDesc', icon: Globe2 },
  { key: 'aqayepardakht', label: 'topup.methodAqayepardakht', description: 'topup.methodAqayepardakhtDesc', icon: Wallet },
  { key: 'variza', label: 'topup.methodVariza', description: 'topup.methodVarizaDesc', icon: Send },
]

function topUpErrorMessage(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    switch (error.message) {
      case 'Payment method is disabled':
        return t('topup.disabledMethod')
      case 'Invalid amount':
        return t('topup.invalidAmount')
      case 'Card-to-card payment is not available right now':
        return t('topup.cardUnavailable')
      case 'Could not create the payment link':
        return t('topup.gatewayUnavailable')
    }
  }
  return apiErrorMessage(error, t)
}

/**
 * Wallet top-up sheet. Creates the payment through wallet_topup, then either
 * shows card details (card-to-card) or opens the gateway outside the WebView.
 * A payment is only reported as done after user_info/payment_history confirm it.
 */
export function TopUpSheet({ needed, onClose, onCredited }: TopUpSheetProps) {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()

  const [amountInput, setAmountInput] = useState(() =>
    String(Math.max(DEFAULT_MIN_TOPUP, Math.ceil(needed))),
  )
  const amount = parseAmount(amountInput)
  const [method, setMethod] = useState<TopUpMethod>('cart_to_offline')
  const [attempt, setAttempt] = useState(0)
  const [result, setResult] = useState<WalletTopUpResult | null>(null)
  const [disabledMethods, setDisabledMethods] = useState<TopUpMethod[]>([])
  const [checking, setChecking] = useState(false)
  const [checkMessage, setCheckMessage] = useState<string | null>(null)
  const [confirmed, setConfirmed] = useState(false)

  // Balance when this order was created and the amount it was created for.
  // The confirmation check compares against these instead of a mount-time
  // snapshot, so an unrelated earlier credit cannot confirm a new payment.
  const balanceAtOrder = useRef<number | null>(null)
  const orderAmount = useRef(0)
  const intent = useMemo(
    () => JSON.stringify({ amount, method, attempt }),
    [amount, method, attempt],
  )

  // Editing the amount or method starts a new payment intent: drop the previous
  // gateway/card result and its baseline.
  useEffect(() => {
    setResult(null)
    setConfirmed(false)
    setCheckMessage(null)
    balanceAtOrder.current = null
  }, [intent])

  const topUp = useMutation({
    mutationFn: () => topUpWallet(amount, method, persistentIdempotencyKey('topup', intent)),
    onSuccess: (data) => {
      // The response arrived, so this intent is settled; a later attempt is a
      // new order. (A lost response keeps the key and replays on retry.)
      clearIdempotencyKeys('topup')
      orderAmount.current = amount
      const cached = queryClient.getQueryData<UserInfo>(queryKeys.userInfo)
      balanceAtOrder.current = cached ? Number(cached.balance) : null
      setResult(data)
      // The receipt deep link reveals the bot handle; cache it for support
      // and referral sharing (the API exposes it nowhere else).
      rememberBotLink(data.receipt_url)
      if (data.payment_url) openPaymentUrl(data.payment_url)
    },
    onError: (error) => {
      haptic.notification('error')
      if (error instanceof ApiError && error.message === 'Payment method is disabled') {
        setDisabledMethods((previous) =>
          previous.includes(method) ? previous : [...previous, method],
        )
      }
    },
  })

  const checkPayment = useCallback(async () => {
    if (!result || checking || confirmed) return
    setChecking(true)
    setCheckMessage(null)
    try {
      const [info, history] = await Promise.all([
        action<UserInfo>('user_info'),
        action<PaymentHistoryItem[]>('payment_history'),
      ])
      queryClient.setQueryData(queryKeys.userInfo, info.obj)
      const row = (history.obj ?? []).find((entry) => entry.id_order === result.order_id)
      const refunded = row ? isPaymentRefunded(row) : false
      const paid = row ? isPaymentPaid(row) : false
      const baseline = balanceAtOrder.current
      const credited =
        !refunded &&
        baseline !== null &&
        Number(info.obj.balance ?? 0) - baseline >= orderAmount.current
      if (paid || credited) {
        setConfirmed(true)
        haptic.notification('success')
        onCredited?.()
        void queryClient.invalidateQueries({ queryKey: queryKeys.paymentHistory })
      } else {
        setCheckMessage(t('topup.notConfirmed'))
      }
    } catch (error) {
      setCheckMessage(apiErrorMessage(error, t))
    } finally {
      setChecking(false)
    }
  }, [result, checking, confirmed, queryClient, onCredited, t])

  // Returning from the gateway or the bot chat re-checks the payment.
  useEffect(() => {
    if (!result || confirmed) return
    let lastCheck = 0
    const handler = () => {
      if (document.visibilityState !== 'visible') return
      const now = Date.now()
      if (now - lastCheck < 1500) return
      lastCheck = now
      void checkPayment()
    }
    return onResume(handler)
  }, [result, confirmed, checkPayment])

  const presets = useMemo(() => {
    const cover = Math.max(DEFAULT_MIN_TOPUP, Math.ceil(needed))
    const values = new Set<number>([cover])
    for (const preset of [50_000, 100_000, 200_000]) {
      if (preset > cover) values.add(preset)
    }
    return [...values].sort((a, b) => a - b).slice(0, 4)
  }, [needed])

  const copyCard = useCallback(async () => {
    const digits = cardDigits(result?.card_number)
    if (!digits) return
    const ok = await copyText(digits)
    if (ok) toast.success(t('common.copied'))
    else toast.error(t('service.copyFailed'))
  }, [result, t])

  const sendReceipt = useCallback(() => {
    const url = result?.receipt_url
    if (!url) return
    // The backend armed the receipt step and already sent the card guide to
    // the chat: point the user there, then leave the mini app. In a browser or
    // an old client close() is unavailable: open the bot chat directly.
    toast.success(t('topup.receiptToast'))
    if (closeApp()) return
    openTelegramLink(url)
  }, [result, t])

  return (
    <Sheet
      open
      onClose={onClose}
      canClose={!topUp.isPending}
      title={t('topup.title')}
      className="z-[60]"
    >
      <div className="space-y-4">
        {!result ? (
          <>
            <div className="space-y-1.5">
              <Label htmlFor="topup-amount">{t('topup.amount')}</Label>
              <Input
                id="topup-amount"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={amountInput}
                onChange={(event) => setAmountInput(event.target.value)}
                disabled={topUp.isPending}
              />
              <div className="flex flex-wrap gap-1.5">
                {presets.map((preset) => (
                  <button
                    key={preset}
                    type="button"
                    onClick={() => {
                      setAmountInput(String(preset))
                      haptic.selection()
                    }}
                    className="min-h-11 rounded-full border border-border bg-background px-2.5 py-1 text-[11px] tabular-nums transition-colors hover:bg-muted"
                  >
                    {formatToman(preset, lang)}
                  </button>
                ))}
              </div>
              <p className="text-[11px] text-muted-foreground">
                {t('topup.minAmount', { amount: formatToman(DEFAULT_MIN_TOPUP, lang) })}
              </p>
            </div>

            <div className="space-y-2">
              <p className="text-sm font-semibold">{t('topup.method')}</p>
              {METHODS.map(({ key, label, description, icon: Icon }) => {
                const disabled = disabledMethods.includes(key)
                const selected = method === key
                return (
                  <button
                    key={key}
                    type="button"
                    aria-pressed={selected}
                    disabled={disabled || topUp.isPending}
                    onClick={() => {
                      setMethod(key)
                      haptic.selection()
                    }}
                    className={cn(
                      'flex w-full items-center gap-3 rounded-xl border p-3 text-start transition-colors',
                      selected ? 'border-brand bg-brand-tint' : 'border-border bg-background hover:bg-muted',
                      disabled && 'cursor-not-allowed opacity-50',
                    )}
                  >
                    <Icon className="size-5 shrink-0 text-brand" aria-hidden />
                    <span className="min-w-0 flex-1">
                      <span className="block text-sm font-medium">{t(label)}</span>
                      <span className="block text-[11px] text-muted-foreground">
                        {disabled ? t('topup.disabledMethod') : t(description)}
                      </span>
                    </span>
                    <span
                      aria-hidden
                      className={cn(
                        'size-4 shrink-0 rounded-full border',
                        selected ? 'border-primary bg-primary' : 'border-border',
                      )}
                    />
                  </button>
                )
              })}
            </div>

            {topUp.isError ? (
              <div
                role="alert"
                className="rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs leading-5 text-destructive"
              >
                {topUpErrorMessage(topUp.error, t)}
              </div>
            ) : null}

            <Button
              className="w-full"
              size="lg"
              onClick={() => topUp.mutate()}
              disabled={topUp.isPending || amount <= 0}
            >
              {topUp.isPending ? t('common.loading') : t('topup.submit')}
            </Button>
          </>
        ) : (
          <>
            {result.method === 'cart_to_offline' ? (
              <div className="space-y-3 rounded-2xl border border-border bg-background/60 p-3">
                <p className="text-xs leading-6 text-muted-foreground">
                  {t('topup.cardInstructions', { amount: formatToman(amount, lang) })}
                </p>
                <div>
                  <p className="text-[11px] text-muted-foreground">{t('topup.cardNumber')}</p>
                  <div className="flex items-center gap-1">
                    <bdi dir="ltr" className="font-mono text-base font-semibold tracking-wide">
                      {formatCardNumber(result.card_number ?? '')}
                    </bdi>
                    <Button
                      variant="ghost"
                      size="icon"
                      aria-label={t('common.copy')}
                      onClick={() => void copyCard()}
                    >
                      <Copy className="size-4" aria-hidden />
                    </Button>
                  </div>
                </div>
                {result.card_name ? (
                  <div>
                    <p className="text-[11px] text-muted-foreground">{t('topup.cardName')}</p>
                    <p className="text-sm font-medium">{result.card_name}</p>
                  </div>
                ) : null}
                {result.receipt_url ? (
                  <Button className="w-full" onClick={sendReceipt}>
                    <Send className="size-4" aria-hidden />
                    {t('topup.sendReceipt')}
                  </Button>
                ) : null}
              </div>
            ) : result.payment_url ? (
              <div className="space-y-2 rounded-2xl border border-border bg-background/60 p-3">
                <p className="text-xs leading-6 text-muted-foreground">
                  {t('topup.gatewayInstructions')}
                </p>
                <Button className="w-full" onClick={() => openPaymentUrl(result.payment_url!)}>
                  <Globe2 className="size-4" aria-hidden />
                  {t('topup.openGateway')}
                </Button>
                <bdi dir="ltr" className="block truncate text-[10px] text-muted-foreground">
                  {result.payment_url}
                </bdi>
              </div>
            ) : null}

            <div className="space-y-2 rounded-2xl border border-border p-3">
              <div className="flex items-center justify-between gap-2">
                <span className="flex items-center gap-2 text-sm font-medium">
                  {confirmed ? (
                    <CheckCircle2 className="size-4 text-success-foreground" aria-hidden />
                  ) : (
                    <Clock className="size-4 text-brand" aria-hidden />
                  )}
                  {confirmed ? t('topup.confirmed') : t('topup.waiting')}
                </span>
              </div>
              {confirmed ? (
                <p className="text-xs text-muted-foreground">{t('topup.confirmedDesc')}</p>
              ) : (
                <>
                  <p className="text-xs leading-5 text-muted-foreground">
                    {checkMessage ?? t('topup.waitingDesc')}
                  </p>
                  <div className="flex gap-2">
                    <Button
                      variant="outline"
                      size="sm"
                      className="flex-1"
                      onClick={() => void checkPayment()}
                      disabled={checking}
                    >
                      {checking ? t('topup.checking') : t('topup.checkNow')}
                    </Button>
                    <Button
                      variant="ghost"
                      size="sm"
                      onClick={() => {
                        setResult(null)
                        setAttempt((value) => value + 1)
                      }}
                    >
                      {t('topup.newPayment')}
                    </Button>
                  </div>
                </>
              )}
            </div>

            {confirmed ? (
              <Button className="w-full" onClick={onClose}>
                {t('common.done')}
              </Button>
            ) : null}
          </>
        )}
      </div>
    </Sheet>
  )
}
