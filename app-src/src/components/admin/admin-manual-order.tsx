import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import { adminManualOrderCreate, type AdminManualOrderPayload } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys, useAdminManualOrderMeta } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminManualOrderResult } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { ErrorState } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/**
 * One stored idempotency key per mutation attempt. `beginAttempt(slot)`
 * bumps the slot serial whenever a new attempt sheet opens (a new distinct
 * attempt); `attemptKey(slot, serial, intent)` caches the key minted by
 * persistentIdempotencyKey for that exact serial+payload intent in a ref,
 * so retrying the still-open sheet reuses the one stored key while an
 * edited payload or a reopened sheet mints a fresh one. Keys are generated
 * inside lib/idempotency (via lib/buying); components never mint keys
 * directly. `clearAttempt` forgets the stored key after success
 * so the same payload can be attempted again as a distinct attempt.
 */
function useAttemptKeys() {
  const serialsRef = useRef<Record<string, number>>({})
  const keysRef = useRef(new Map<string, string>())
  const beginAttempt = (slot: string): number => {
    const next = (serialsRef.current[slot] ?? 0) + 1
    serialsRef.current[slot] = next
    return next
  }
  const attemptKey = (slot: string, serial: number, intent: string): string => {
    const cacheId = `${slot}|${serial}|${intent}`
    const existing = keysRef.current.get(cacheId)
    if (existing) return existing
    const intentKey = JSON.stringify({ serial, intent })
    const key = persistentIdempotencyKey(`admin-${slot}`, intentKey)
    keysRef.current.set(cacheId, key)
    return key
  }
  const clearAttempt = (slot: string, serial: number, intent: string): void => {
    keysRef.current.delete(`${slot}|${serial}|${intent}`)
    clearIdempotencyKey(`admin-${slot}`, JSON.stringify({ serial, intent }))
  }
  return { beginAttempt, attemptKey, clearAttempt }
}

const SLOT = 'manual-order'

interface ManualOrderAttempt {
  serial: number
  intent: string
  payload: AdminManualOrderPayload
}

function manualOrderErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'insufficient_balance') return t('admin.manualOrderInsufficient')
    if (error.message === 'username_exists') return t('admin.manualOrderUsernameExists')
    if (error.message === 'panel_user_exists') return t('admin.manualOrderPanelUserExists')
    if (error.message === 'no_inventory') return t('admin.manualOrderNoInventory')
    if (error.message === 'price_changed') return t('admin.manualOrderPriceChanged')
    if (error.message === 'panel_failed') return t('admin.manualOrderPanelFailed')
  }
  return apiErrorMessage(error, t)
}

/**
 * Orders tab: create a service for one customer from a panel product. The
 * target id is debounced before the meta read, the price always comes from
 * the server, and the explicit confirm sheet echoes that exact price as
 * `expected_price` under one persistent per-attempt idempotency key so a
 * retry can never charge twice.
 */
export function AdminManualOrder() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()

  const [targetUserId, setTargetUserId] = useState('')
  const [lookupUserId, setLookupUserId] = useState(0)
  const [panelName, setPanelName] = useState('')
  const [productId, setProductId] = useState(0)
  const [username, setUsername] = useState('')
  const [mode, setMode] = useState<'pay' | 'free'>('pay')
  const [note, setNote] = useState('')
  const [confirm, setConfirm] = useState<ManualOrderAttempt | null>(null)
  const [confirmError, setConfirmError] = useState('')
  const [result, setResult] = useState<AdminManualOrderResult | null>(null)

  const parsedUserId = parseIntegerInput(targetUserId) ?? 0

  // Debounce the id so typing a customer id does not fire one GET per keystroke.
  useEffect(() => {
    const timer = setTimeout(() => setLookupUserId(parsedUserId), 300)
    return () => clearTimeout(timer)
  }, [parsedUserId])

  const meta = useAdminManualOrderMeta(true, lookupUserId, panelName, productId)
  const panels = meta.data?.panels ?? []
  const products = meta.data?.products ?? []

  useEffect(() => {
    if (panelName === '' && meta.data && meta.data.panels.length > 0) {
      setPanelName(meta.data.panels[0].name)
    }
  }, [panelName, meta.data])

  useEffect(() => {
    if (productId === 0 || !meta.data) return
    if (!meta.data.products.some((item) => item.id === productId)) setProductId(0)
  }, [meta.data, productId])

  const price = meta.data?.price ?? null
  const normalizedUsername = username.trim().toLowerCase()
  const valid =
    parsedUserId > 0 &&
    lookupUserId === parsedUserId &&
    meta.data?.user?.id === String(parsedUserId) &&
    panelName !== '' &&
    productId > 0 &&
    /^[a-z0-9_]{3,32}$/.test(normalizedUsername) &&
    price !== null

  const create = useMutation({
    mutationFn: (attempt: ManualOrderAttempt) =>
      adminManualOrderCreate(attempt.payload, keys.attemptKey(SLOT, attempt.serial, attempt.intent)),
    onSuccess: (data, attempt) => {
      keys.clearAttempt(SLOT, attempt.serial, attempt.intent)
      setResult(data)
      setConfirm(null)
      setConfirmError('')
      setUsername('')
      setNote('')
      haptic.notification('success')
      toast.success(t('admin.manualOrderCreated'))
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
    },
    onError: (error) => {
      const message = manualOrderErrorText(error, t)
      if (error instanceof ApiError && error.message === 'price_changed') {
        setConfirm(null)
        setConfirmError('')
        void queryClient.invalidateQueries({ queryKey: ['admin', 'manual-order-meta'] })
      } else {
        setConfirmError(message)
      }
      haptic.notification('error')
      toast.error(message)
    },
  })

  const openConfirm = () => {
    if (!valid) return
    haptic.selection()
    setConfirmError('')
    const payload: AdminManualOrderPayload = {
      target_user_id: parsedUserId,
      panel_name: panelName,
      product_id: productId,
      username: normalizedUsername,
      mode,
      expected_price: price ?? 0,
      note,
    }
    setConfirm({
      serial: keys.beginAttempt(SLOT),
      intent: JSON.stringify(payload),
      payload,
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-manual-order">
      <div>
        <h2 className="text-sm font-semibold">{t('admin.manualOrderTitle')}</h2>
        <p className="text-[11px] text-muted-foreground">{t('admin.manualOrderDesc')}</p>
      </div>

      <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
        <div className="space-y-1">
          <Label htmlFor="admin-manual-order-user">{t('admin.manualOrderUser')}</Label>
          <Input
            id="admin-manual-order-user"
            data-testid="admin-manual-order-user"
            inputMode="numeric"
            autoComplete="off"
            value={targetUserId}
            onChange={(event) => {
              setConfirmError('')
              setTargetUserId(event.target.value)
            }}
          />
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-manual-order-panel">{t('admin.manualOrderPanel')}</Label>
          <select
            id="admin-manual-order-panel"
            data-testid="admin-manual-order-panel"
            className={SELECT_CLASS}
            value={panelName}
            onChange={(event) => {
              haptic.selection()
              setConfirmError('')
              setPanelName(event.target.value)
              setProductId(0)
            }}
          >
            {panels.map((panel) => (
              <option key={panel.name} value={panel.name}>
                {panel.name}
              </option>
            ))}
          </select>
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-manual-order-product">{t('admin.manualOrderProduct')}</Label>
          <select
            id="admin-manual-order-product"
            data-testid="admin-manual-order-product"
            className={SELECT_CLASS}
            value={String(productId)}
            onChange={(event) => {
              haptic.selection()
              setConfirmError('')
              setProductId(Number(event.target.value))
            }}
          >
            <option value="0">-</option>
            {products.map((item) => (
              <option key={item.id} value={String(item.id)}>
                {item.name}
              </option>
            ))}
          </select>
        </div>

        {meta.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(meta.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void meta.refetch()}
          />
        ) : null}

        <div
          data-testid="admin-manual-order-summary"
          className="space-y-1 rounded-xl bg-muted/40 p-3 text-[11px] text-muted-foreground"
        >
          <p>
            {t('admin.manualOrderBalance')}:{' '}
            {meta.data?.user ? formatNumber(meta.data.user.balance, lang) : '—'}
          </p>
          <p>
            {t('admin.manualOrderPrice')}: {price !== null ? formatNumber(price, lang) : '—'}
          </p>
          {mode === 'pay' && meta.data?.can_pay === false ? (
            <p className="text-destructive">{t('admin.manualOrderCannotPay')}</p>
          ) : null}
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-manual-order-username">{t('admin.manualOrderUsername')}</Label>
          <Input
            id="admin-manual-order-username"
            data-testid="admin-manual-order-username"
            autoComplete="off"
            dir="ltr"
            value={username}
            onChange={(event) => {
              setConfirmError('')
              setUsername(event.target.value)
            }}
          />
        </div>

        <div className="space-y-1">
          <Label>{t('admin.manualOrderMode')}</Label>
          <div className="flex gap-2">
            <Button
              variant={mode === 'pay' ? 'primary' : 'outline'}
              size="sm"
              className="flex-1"
              data-testid="admin-manual-order-mode-pay"
              onClick={() => {
                haptic.selection()
                setConfirmError('')
                setMode('pay')
              }}
            >
              {t('admin.manualOrderModePay')}
            </Button>
            <Button
              variant={mode === 'free' ? 'primary' : 'outline'}
              size="sm"
              className="flex-1"
              data-testid="admin-manual-order-mode-free"
              onClick={() => {
                haptic.selection()
                setConfirmError('')
                setMode('free')
              }}
            >
              {t('admin.manualOrderModeFree')}
            </Button>
          </div>
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-manual-order-note">{t('admin.manualOrderNote')}</Label>
          <Textarea
            id="admin-manual-order-note"
            data-testid="admin-manual-order-note"
            value={note}
            onChange={(event) => {
              setConfirmError('')
              setNote(event.target.value)
            }}
          />
        </div>

        <Button
          className="w-full"
          data-testid="admin-manual-order-create"
          disabled={!valid || create.isPending}
          onClick={openConfirm}
        >
          {t('admin.manualOrderReview')}
        </Button>

        {result ? (
          <p data-testid="admin-manual-order-result" className="text-[11px] text-success-foreground">
            {t('admin.manualOrderResult', { username: result.username })}
          </p>
        ) : null}
      </div>

      {confirm ? (
        <ConfirmSheet
          title={t('admin.manualOrderConfirmTitle')}
          description={
            confirmError ||
            t('admin.manualOrderConfirmDesc', {
              user: String(confirm.payload.target_user_id),
              panel: String(confirm.payload.panel_name),
              product:
                meta.data?.products.find((item) => item.id === confirm.payload.product_id)?.name ??
                '',
              price:
                confirm.payload.mode === 'pay' ? String(confirm.payload.expected_price) : '0',
            })
          }
          confirmLabel={t('admin.manualOrderConfirm')}
          pending={create.isPending}
          destructive={confirm.payload.mode === 'pay'}
          onClose={() => {
            if (!create.isPending) {
              setConfirm(null)
              setConfirmError('')
            }
          }}
          onConfirm={() => create.mutate(confirm)}
        />
      ) : null}
    </section>
  )
}
