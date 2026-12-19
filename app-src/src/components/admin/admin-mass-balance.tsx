import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Wallet } from 'lucide-react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import { adminUsersMassBalance } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { parseIntegerInput } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys, useAdminMassBalanceMeta } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminMassBalanceCounts } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/** Server values are rendered through these literal maps so every key is greppable. */
const AGENT_LABEL_KEYS: Record<string, TranslationKey> = {
  all: 'admin.massBalanceAgent.all',
  f: 'admin.massBalanceAgent.f',
  n: 'admin.massBalanceAgent.n',
  n2: 'admin.massBalanceAgent.n2',
}

const CUSTOMER_LABEL_KEYS: Record<string, TranslationKey> = {
  all: 'admin.massBalanceCustomer.all',
  customer: 'admin.massBalanceCustomer.customer',
  notcustomer: 'admin.massBalanceCustomer.notcustomer',
}

/** Literal dictionary key for a server value, or the raw value when unknown. */
function labelFor(labels: Record<string, TranslationKey>, value: string, t: TFunction): string {
  if (!Object.prototype.hasOwnProperty.call(labels, value)) return value
  return t(labels[value])
}

function massBalanceErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'queue_busy') return t('admin.queueBusy')
    if (error.message === 'overflow') return t('admin.massBalanceOverflow')
    if (error.message === 'no_recipients') return t('admin.massBalanceNoTargets')
    if (error.message === 'conflict') return t('admin.massBalanceConflict')
    if (error.message === 'invalid') return t('admin.massBalanceInvalid')
  }
  return apiErrorMessage(error, t)
}

/**
 * One stored idempotency key per mutation attempt. `beginAttempt(slot)`
 * bumps the slot serial whenever a new attempt sheet opens (a new distinct
 * attempt); `attemptKey(slot, serial, intent)` caches the key minted by
 * persistentIdempotencyKey for that exact serial+payload intent in a ref,
 * so retrying the still-open sheet reuses the one stored key while a
 * reopened sheet mints a fresh one. Keys are generated inside
 * lib/idempotency; components never mint keys directly. `clearAttempt`
 * forgets the stored key after success so the same payload can be attempted
 * again as a distinct attempt.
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

interface MassBalancePayload {
  amount: number
  agent: string
  customer_type: string
  notify: boolean
}

interface MassBalanceConfirm {
  serial: number
  intent: string
  payload: MassBalancePayload
}

/**
 * Mass-balance section for the Users tab: pick an agent group and customer
 * type, watch the live target count, enter a positive amount and confirm the
 * keyed batch credit explicitly. The confirm sheet stays open on failure so a
 * retry replays the same stored idempotency key instead of crediting twice.
 */
export function AdminMassBalance() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()

  const [agent, setAgent] = useState('all')
  const [customerType, setCustomerType] = useState('all')
  const [amount, setAmount] = useState('')
  const [notify, setNotify] = useState(false)
  const [confirm, setConfirm] = useState<MassBalanceConfirm | null>(null)
  const [confirmError, setConfirmError] = useState('')

  const meta = useAdminMassBalanceMeta(true)

  const counts = meta.data ? meta.data.counts : undefined
  const count = counts?.[agent]?.[customerType as keyof AdminMassBalanceCounts] ?? 0
  const amountValue = parseIntegerInput(amount) ?? 0
  const valid = amountValue > 0 && count > 0

  const apply = useMutation({
    mutationFn: (attempt: MassBalanceConfirm) =>
      adminUsersMassBalance(
        attempt.payload,
        keys.attemptKey('mass-balance', attempt.serial, attempt.intent),
      ),
    onSuccess: (_result, attempt) => {
      keys.clearAttempt('mass-balance', attempt.serial, attempt.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setConfirm(null)
      setConfirmError('')
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
    },
    onError: (error) => {
      const message = massBalanceErrorText(error, t)
      setConfirmError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const openConfirm = () => {
    if (!valid) return
    const payload: MassBalancePayload = {
      amount: amountValue,
      agent,
      customer_type: customerType,
      notify,
    }
    haptic.selection()
    setConfirmError('')
    setConfirm({
      serial: keys.beginAttempt('mass-balance'),
      intent: JSON.stringify(payload),
      payload,
    })
  }

  const closeConfirm = () => {
    setConfirm(null)
    setConfirmError('')
  }

  return (
    <section data-testid="admin-mass-balance" className="space-y-4">
      <div className="space-y-1">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Wallet className="size-4 text-brand" aria-hidden />
          {t('admin.massBalanceTitle')}
        </h2>
        <p className="text-[11px] leading-6 text-muted-foreground">{t('admin.massBalanceDesc')}</p>
      </div>

      {meta.isPending ? (
        <ListSkeleton rows={3} />
      ) : meta.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(meta.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void meta.refetch()}
        />
      ) : meta.data ? (
        <div className="space-y-3 rounded-2xl border border-border bg-card p-3">
          <div className="space-y-1">
            <Label htmlFor="admin-mass-balance-agent">{t('admin.massBalanceAgent')}</Label>
            <select
              id="admin-mass-balance-agent"
              className={SELECT_CLASS}
              value={agent}
              onChange={(event) => setAgent(event.target.value)}
            >
              {meta.data.agents.map((item) => (
                <option key={item} value={item}>
                  {labelFor(AGENT_LABEL_KEYS, item, t)}
                </option>
              ))}
            </select>
          </div>

          <div className="space-y-1">
            <Label htmlFor="admin-mass-balance-customer-type">
              {t('admin.massBalanceCustomerType')}
            </Label>
            <select
              id="admin-mass-balance-customer-type"
              className={SELECT_CLASS}
              value={customerType}
              onChange={(event) => setCustomerType(event.target.value)}
            >
              {meta.data.customer_types.map((item) => (
                <option key={item} value={item}>
                  {labelFor(CUSTOMER_LABEL_KEYS, item, t)}
                </option>
              ))}
            </select>
          </div>

          <div className="space-y-1">
            <Label htmlFor="admin-mass-balance-amount">{t('admin.massBalanceAmount')}</Label>
            <div className="relative" dir="ltr">
              <span
                className="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground"
                aria-hidden
              >
                +
              </span>
              <Input
                id="admin-mass-balance-amount"
                className="ps-7"
                inputMode="numeric"
                autoComplete="off"
                value={amount}
                onChange={(event) => setAmount(event.target.value)}
              />
            </div>
          </div>

          <div className="flex items-center gap-2">
            <input
              id="admin-mass-balance-notify"
              type="checkbox"
              className="size-4 rounded border-input"
              checked={notify}
              onChange={(event) => setNotify(event.target.checked)}
            />
            <Label htmlFor="admin-mass-balance-notify">{t('admin.massBalanceNotify')}</Label>
          </div>

          <p
            data-testid="admin-mass-balance-targets"
            className="text-[11px] text-muted-foreground"
          >
            {t('admin.massBalanceTargets', { count, amount: amountValue })}
          </p>

          <Button
            className="w-full"
            data-testid="admin-mass-balance-apply"
            disabled={!valid || apply.isPending}
            onClick={openConfirm}
          >
            {t('admin.massBalanceApply')}
          </Button>
        </div>
      ) : null}

      {confirm ? (
        <ConfirmSheet
          title={t('admin.massBalanceConfirmTitle')}
          description={
            confirmError ||
            t('admin.massBalanceConfirmDesc', { count, amount: confirm.payload.amount })
          }
          confirmLabel={t('admin.massBalanceApply')}
          pending={apply.isPending}
          destructive
          onConfirm={() => apply.mutate(confirm)}
          onClose={closeConfirm}
        />
      ) : null}
    </section>
  )
}
