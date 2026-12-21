import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CreditCard } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminCardAdd,
  adminCardDelete,
  adminCardSettingsSet,
  adminCardShowcardSet,
  adminUserCardVisibilityBatch,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { cn } from '../../lib/cn'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminCardSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminCard, AdminCardRole, AdminCardVisibilityScope } from '../../lib/types'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/** Largest amount the card limit settings accept. */
const MAX_AMOUNT = 2147483647

const CARD_ROLES: readonly AdminCardRole[] = ['f', 'n', 'n2', 'allusers']

const ROLE_LABEL_KEYS: Record<AdminCardRole, TranslationKey> = {
  f: 'admin.depositRole.f',
  n: 'admin.depositRole.n',
  n2: 'admin.depositRole.n2',
  allusers: 'admin.depositRole.allusers',
}

const SHOWCARD_SCOPES: readonly AdminCardVisibilityScope[] = [
  'all',
  'non_agents',
  'setting_only',
]

const SCOPE_LABEL_KEYS: Record<AdminCardVisibilityScope, TranslationKey> = {
  all: 'admin.cardShowcardScope.all',
  non_agents: 'admin.cardShowcardScope.non_agents',
  setting_only: 'admin.cardShowcardScope.setting_only',
}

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

function cardErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'card_exists') return t('admin.cardExists')
    if (error.message === 'already_deleted') return t('admin.alreadyDeleted')
  }
  return apiErrorMessage(error, t)
}

interface ShowcardConfirm {
  enabled: boolean
  scope: AdminCardVisibilityScope
  serial: number
}

/**
 * Card settings section: masked card-number list with add/delete, the
 * card-to-card support handles and offline-PV switch, the global show-card
 * switch with an explicit scope, per-role card limits and the keyed batch
 * card-visibility form. Every control owns its mutation state and inline
 * error; destructive/global writes are ConfirmSheet-gated with stored
 * attempt keys so a retry of the same attempt replays the same key.
 */
export function AdminCardSettings() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const cards = useAdminCardSettings(true)
  const data = cards.data

  const [numberInput, setNumberInput] = useState('')
  const [nameInput, setNameInput] = useState('')
  const [addError, setAddError] = useState('')
  const [deleteCard, setDeleteCard] = useState<AdminCard | null>(null)
  const [deleteSerial, setDeleteSerial] = useState(0)
  const [deleteError, setDeleteError] = useState('')
  const [supportUsernameInput, setSupportUsernameInput] = useState('')
  const [supportUsernameError, setSupportUsernameError] = useState('')
  const [supportIdInput, setSupportIdInput] = useState('')
  const [supportIdError, setSupportIdError] = useState('')
  const [offlineError, setOfflineError] = useState('')
  const [scope, setScope] = useState<AdminCardVisibilityScope>('all')
  const [showcardConfirm, setShowcardConfirm] = useState<ShowcardConfirm | null>(null)
  const [showcardError, setShowcardError] = useState('')
  const [minRole, setMinRole] = useState<AdminCardRole>('f')
  const [minValueInput, setMinValueInput] = useState('')
  const [minError, setMinError] = useState('')
  const [maxInput, setMaxInput] = useState('')
  const [maxError, setMaxError] = useState('')
  const [batchInput, setBatchInput] = useState('')
  const [batchError, setBatchError] = useState('')
  const [batchSkipped, setBatchSkipped] = useState<string[]>([])

  const supportUsername = data?.support_username
  const supportId = data?.support_id
  const minValue = data?.card_min[minRole]
  const cardMax = data?.card_max

  useEffect(() => {
    if (supportUsername !== undefined) setSupportUsernameInput(supportUsername)
  }, [supportUsername])

  useEffect(() => {
    if (supportId !== undefined) setSupportIdInput(supportId)
  }, [supportId])

  useEffect(() => {
    if (minValue !== undefined) setMinValueInput(String(minValue))
  }, [minValue])

  useEffect(() => {
    if (cardMax !== undefined) setMaxInput(String(cardMax))
  }, [cardMax])

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const failWith = (error: unknown, setError: (message: string) => void) => {
    const message = apiErrorMessage(error, t)
    setError(message)
    haptic.notification('error')
    toast.error(message)
    invalidateAdmin()
  }

  const addCard = useMutation({
    mutationFn: (v: { number: string; name: string }) => adminCardAdd(v.number, v.name),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setNumberInput('')
      setNameInput('')
      setAddError('')
      invalidateAdmin()
    },
    onError: (error) => {
      const message = cardErrorText(error, t)
      setAddError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const deleteCardMutation = useMutation({
    mutationFn: (v: { cardRef: string; serial: number; intent: string }) =>
      adminCardDelete(v.cardRef, keys.attemptKey('admin-card-delete', v.serial, v.intent)),
    onSuccess: (_result, v) => {
      keys.clearAttempt('admin-card-delete', v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteCard(null)
      setDeleteError('')
    },
    onError: (error) => {
      const message = cardErrorText(error, t)
      setDeleteError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const saveSupportUsername = useMutation({
    mutationFn: (value: string) => adminCardSettingsSet('support_username', value),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setSupportUsernameError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setSupportUsernameError),
  })

  const saveSupportId = useMutation({
    mutationFn: (value: string) => adminCardSettingsSet('support_id', value),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setSupportIdError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setSupportIdError),
  })

  const saveOfflinePv = useMutation({
    mutationFn: (enabled: boolean) => adminCardSettingsSet('offline_pv', enabled),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setOfflineError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setOfflineError),
  })

  const saveShowcard = useMutation({
    mutationFn: (v: {
      enabled: boolean
      scope: AdminCardVisibilityScope
      serial: number
      intent: string
    }) =>
      adminCardShowcardSet(
        v.enabled,
        v.scope,
        keys.attemptKey('admin-card-showcard', v.serial, v.intent),
      ),
    onSuccess: (_result, v) => {
      keys.clearAttempt('admin-card-showcard', v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setShowcardConfirm(null)
      setShowcardError('')
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setShowcardError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const saveMin = useMutation({
    mutationFn: (v: { amount: number; role: AdminCardRole }) =>
      adminCardSettingsSet('card_min', v.amount, v.role),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setMinError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setMinError),
  })

  const saveMax = useMutation({
    mutationFn: (amount: number) => adminCardSettingsSet('card_max', amount),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setMaxError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setMaxError),
  })

  const batchEnable = useMutation({
    mutationFn: (v: { userIds: string; key: string }) =>
      adminUserCardVisibilityBatch(v.userIds, v.key),
    onSuccess: (result, v) => {
      clearIdempotencyKey('admin-card-batch', JSON.stringify({ user_ids: v.userIds }))
      setBatchError('')
      invalidateAdmin()
      if (result.skipped.length > 0) {
        haptic.notification('warning')
        toast.warning(t('admin.cardBatchSkippedToast', { count: result.skipped.length }))
        setBatchSkipped(result.skipped)
        // Keep unresolved ids in the input so they can be corrected and retried.
        setBatchInput(result.skipped.join(', '))
        return
      }
      setBatchSkipped([])
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setBatchInput('')
    },
    onError: (error) => failWith(error, setBatchError),
  })

  const parseBoundedAmount = (value: string): number | null => {
    const parsed = parseIntegerInput(value)
    if (parsed === null || parsed < 0 || parsed > MAX_AMOUNT) return null
    return parsed
  }

  const submitSupportUsername = () => {
    const clean = supportUsernameInput.trim()
    if (!/^@?[A-Za-z0-9_]{1,64}$/.test(clean)) {
      setSupportUsernameError(t('admin.cardHandleInvalid'))
      return
    }
    setSupportUsernameError('')
    saveSupportUsername.mutate(clean)
  }

  const submitSupportId = () => {
    const clean = supportIdInput.trim()
    if (!/^@?[A-Za-z0-9_]{1,64}$/.test(clean)) {
      setSupportIdError(t('admin.cardHandleInvalid'))
      return
    }
    setSupportIdError('')
    saveSupportId.mutate(clean)
  }

  const submitMin = () => {
    const parsed = parseBoundedAmount(minValueInput)
    if (parsed === null) {
      setMinError(t('admin.invalidNumber'))
      return
    }
    setMinError('')
    saveMin.mutate({ amount: parsed, role: minRole })
  }

  const submitMax = () => {
    const parsed = parseBoundedAmount(maxInput)
    if (parsed === null) {
      setMaxError(t('admin.invalidNumber'))
      return
    }
    setMaxError('')
    saveMax.mutate(parsed)
  }

  const openDelete = (card: AdminCard) => {
    haptic.selection()
    setDeleteError('')
    setDeleteSerial(keys.beginAttempt('admin-card-delete'))
    setDeleteCard(card)
  }

  const openShowcard = () => {
    if (!data) return
    haptic.selection()
    setShowcardError('')
    setShowcardConfirm({
      enabled: !data.showcard,
      scope,
      serial: keys.beginAttempt('admin-card-showcard'),
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-card-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <CreditCard className="size-4 text-brand" aria-hidden />
        {t('admin.cardSettingsTitle')}
        <HelpMark label={t('help.settings.card.title')} title={t('help.settings.card.title')}>
          {t('help.settings.card.body')}
        </HelpMark>
      </h2>

      {cards.isPending ? (
        <ListSkeleton rows={3} />
      ) : cards.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(cards.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void cards.refetch()}
        />
      ) : data ? (
        <div className="space-y-3">
          <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.cardsTitle')}</h3>
            {data.cards.length === 0 ? (
              <p className="text-[11px] text-muted-foreground">{t('admin.cardsEmpty')}</p>
            ) : (
              <ul className="divide-y divide-border">
                {data.cards.map((card) => (
                  <li
                    key={card.ref}
                    data-testid="admin-card-row"
                    className="flex items-center justify-between gap-2 py-2"
                  >
                    <div className="min-w-0">
                      <bdi
                        dir="ltr"
                        className="block truncate font-mono text-xs font-semibold"
                      >
                        {card.hint}
                      </bdi>
                      <p className="truncate text-[11px] text-muted-foreground">
                        {card.namecard}
                      </p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      className="shrink-0 text-destructive"
                      data-testid={`admin-card-delete-${card.ref}`}
                      aria-label={t('admin.cardDelete')}
                      disabled={deleteCardMutation.isPending}
                      onClick={() => openDelete(card)}
                    >
                      {t('common.delete')}
                    </Button>
                  </li>
                ))}
              </ul>
            )}

            <div className="space-y-2 border-t border-border pt-2">
              <div className="space-y-1">
                <Label htmlFor="admin-card-number">{t('admin.cardNumber')}</Label>
                <Input
                  id="admin-card-number"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={numberInput}
                  onChange={(event) => {
                    setNumberInput(event.target.value)
                    setAddError('')
                  }}
                />
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-card-name">{t('admin.cardName')}</Label>
                <Input
                  id="admin-card-name"
                  autoComplete="off"
                  value={nameInput}
                  onChange={(event) => {
                    setNameInput(event.target.value)
                    setAddError('')
                  }}
                />
              </div>
              {addError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {addError}
                </p>
              ) : null}
              <Button
                size="sm"
                data-testid="admin-card-add"
                disabled={!numberInput.trim() || !nameInput.trim() || addCard.isPending}
                onClick={() => {
                  setAddError('')
                  addCard.mutate({ number: numberInput.trim(), name: nameInput.trim() })
                }}
              >
                {addCard.isPending ? t('common.loading') : t('admin.cardAdd')}
              </Button>
            </div>
          </div>

          <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <div className="space-y-1">
              <Label htmlFor="admin-card-support-username">
                {t('admin.cardSupportUsername')}
              </Label>
              <Input
                id="admin-card-support-username"
                dir="ltr"
                autoComplete="off"
                value={supportUsernameInput}
                onChange={(event) => {
                  setSupportUsernameInput(event.target.value)
                  setSupportUsernameError('')
                }}
              />
              {supportUsernameError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {supportUsernameError}
                </p>
              ) : null}
              <Button
                size="sm"
                data-testid="admin-card-support-username-save"
                disabled={saveSupportUsername.isPending}
                onClick={submitSupportUsername}
              >
                {saveSupportUsername.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </div>

            <div className="space-y-1">
              <Label htmlFor="admin-card-support-id">{t('admin.cardSupportId')}</Label>
              <Input
                id="admin-card-support-id"
                dir="ltr"
                autoComplete="off"
                value={supportIdInput}
                onChange={(event) => {
                  setSupportIdInput(event.target.value)
                  setSupportIdError('')
                }}
              />
              {supportIdError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {supportIdError}
                </p>
              ) : null}
              <Button
                size="sm"
                data-testid="admin-card-support-id-save"
                disabled={saveSupportId.isPending}
                onClick={submitSupportId}
              >
                {saveSupportId.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </div>

            <div className="flex items-center justify-between gap-3">
              <span className="min-w-0 flex-1 text-xs">{t('admin.cardOfflinePv')}</span>
              <button
                type="button"
                role="switch"
                aria-checked={data.offline_pv}
                aria-label={t('admin.cardOfflinePv')}
                aria-busy={saveOfflinePv.isPending || undefined}
                data-testid="admin-card-offline-pv"
                disabled={saveOfflinePv.isPending}
                onClick={() => {
                  haptic.selection()
                  setOfflineError('')
                  saveOfflinePv.mutate(!data.offline_pv)
                }}
                className="inline-flex min-h-11 shrink-0 items-center disabled:opacity-50"
              >
                <span
                  className={cn(
                    'relative h-7 w-12 shrink-0 rounded-full transition-colors',
                    data.offline_pv ? 'bg-primary' : 'bg-muted',
                  )}
                >
                  <span
                    className={cn(
                      'absolute top-1/2 size-6 -translate-y-1/2 rounded-full shadow transition-all',
                      saveOfflinePv.isPending && 'animate-pulse',
                      data.offline_pv
                        ? 'bg-primary-foreground start-[calc(100%-1.75rem)]'
                        : 'bg-white start-1',
                    )}
                  />
                </span>
              </button>
            </div>
            {offlineError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {offlineError}
              </p>
            ) : null}
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.cardShowcardTitle')}</h3>
            <div className="space-y-1">
              <Label htmlFor="admin-card-showcard-scope">
                {t('admin.cardShowcardScopeLabel')}
              </Label>
              <select
                id="admin-card-showcard-scope"
                className={SELECT_CLASS}
                value={scope}
                onChange={(event) => {
                  setScope(event.target.value as AdminCardVisibilityScope)
                  setShowcardError('')
                }}
              >
                {SHOWCARD_SCOPES.map((item) => (
                  <option key={item} value={item}>
                    {t(SCOPE_LABEL_KEYS[item])}
                  </option>
                ))}
              </select>
            </div>
            <div className="flex items-center justify-between gap-3">
              <span className="min-w-0 flex-1 text-xs">{t('admin.cardShowcardTitle')}</span>
              <button
                type="button"
                role="switch"
                aria-checked={data.showcard}
                aria-label={t('admin.cardShowcardTitle')}
                aria-busy={saveShowcard.isPending || undefined}
                data-testid="admin-card-showcard"
                disabled={saveShowcard.isPending}
                onClick={openShowcard}
                className="inline-flex min-h-11 shrink-0 items-center disabled:opacity-50"
              >
                <span
                  className={cn(
                    'relative h-7 w-12 shrink-0 rounded-full transition-colors',
                    data.showcard ? 'bg-primary' : 'bg-muted',
                  )}
                >
                  <span
                    className={cn(
                      'absolute top-1/2 size-6 -translate-y-1/2 rounded-full shadow transition-all',
                      saveShowcard.isPending && 'animate-pulse',
                      data.showcard
                        ? 'bg-primary-foreground start-[calc(100%-1.75rem)]'
                        : 'bg-white start-1',
                    )}
                  />
                </span>
              </button>
            </div>
          </div>

          <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.cardMinTitle')}</h3>
            <div className="overflow-x-auto">
              <table className="w-full text-[11px]">
                <thead>
                  <tr>
                    {CARD_ROLES.map((role) => (
                      <th
                        key={role}
                        className="px-1 py-1 text-start font-medium text-muted-foreground"
                      >
                        {t(ROLE_LABEL_KEYS[role])}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  <tr>
                    {CARD_ROLES.map((role) => (
                      <td
                        key={role}
                        data-testid={`admin-card-min-value-${role}`}
                        className="px-1 py-1"
                      >
                        {formatNumber(data.card_min[role], lang)}
                      </td>
                    ))}
                  </tr>
                </tbody>
              </table>
            </div>

            <div className="grid gap-2 sm:grid-cols-2">
              <div className="space-y-1">
                <Label htmlFor="admin-card-min-role">{t('admin.depositLimitRole')}</Label>
                <select
                  id="admin-card-min-role"
                  className={SELECT_CLASS}
                  value={minRole}
                  onChange={(event) => {
                    setMinRole(event.target.value as AdminCardRole)
                    setMinError('')
                  }}
                >
                  {CARD_ROLES.map((role) => (
                    <option key={role} value={role}>
                      {t(ROLE_LABEL_KEYS[role])}
                    </option>
                  ))}
                </select>
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-card-min-value">{t('admin.cardMinValue')}</Label>
                <Input
                  id="admin-card-min-value"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={minValueInput}
                  onChange={(event) => {
                    setMinValueInput(event.target.value)
                    setMinError('')
                  }}
                />
              </div>
            </div>
            {minError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {minError}
              </p>
            ) : null}
            <Button
              size="sm"
              data-testid="admin-card-min-save"
              disabled={saveMin.isPending}
              onClick={submitMin}
            >
              {saveMin.isPending ? t('common.loading') : t('common.save')}
            </Button>

            <div className="space-y-1 border-t border-border pt-2">
              <Label htmlFor="admin-card-max">{t('admin.cardMax')}</Label>
              <Input
                id="admin-card-max"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={maxInput}
                onChange={(event) => {
                  setMaxInput(event.target.value)
                  setMaxError('')
                }}
              />
              {maxError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {maxError}
                </p>
              ) : null}
              <Button
                size="sm"
                data-testid="admin-card-max-save"
                disabled={saveMax.isPending}
                onClick={submitMax}
              >
                {saveMax.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </div>
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.cardBatchTitle')}</h3>
            <Input
              id="admin-card-batch-user-ids"
              dir="ltr"
              autoComplete="off"
              placeholder={t('admin.cardBatchPlaceholder')}
              value={batchInput}
              onChange={(event) => {
                setBatchInput(event.target.value)
                setBatchError('')
                setBatchSkipped([])
              }}
            />
            {batchError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {batchError}
              </p>
            ) : null}
            {batchSkipped.length > 0 ? (
              <p
                role="status"
                data-testid="admin-card-batch-skipped"
                className="rounded-xl border border-warning/30 bg-warning/10 p-2 text-[11px] text-warning-foreground"
              >
                {t('admin.cardBatchSkipped', { ids: batchSkipped.join(', ') })}
              </p>
            ) : null}
            <Button
              size="sm"
              data-testid="admin-card-batch-enable"
              disabled={!batchInput.trim() || batchEnable.isPending}
              onClick={() => {
                const userIds = batchInput.trim()
                if (!userIds) return
                setBatchError('')
                batchEnable.mutate({
                  userIds,
                  key: persistentIdempotencyKey(
                    'admin-card-batch',
                    JSON.stringify({ user_ids: userIds }),
                  ),
                })
              }}
            >
              {batchEnable.isPending ? t('common.loading') : t('admin.cardBatchEnable')}
            </Button>
          </div>
        </div>
      ) : null}

      {deleteCard ? (
        <ConfirmSheet
          title={t('admin.cardDeleteTitle')}
          description={deleteError || t('admin.cardDeleteDesc')}
          confirmLabel={t('common.delete')}
          pending={deleteCardMutation.isPending}
          destructive
          onConfirm={() => {
            const intent = JSON.stringify({ card_ref: deleteCard.ref })
            deleteCardMutation.mutate({
              cardRef: deleteCard.ref,
              serial: deleteSerial,
              intent,
            })
          }}
          onClose={() => {
            setDeleteCard(null)
            setDeleteError('')
          }}
        />
      ) : null}

      {showcardConfirm ? (
        <ConfirmSheet
          title={t('admin.cardShowcardTitle')}
          description={showcardError || t('admin.cardShowcardDesc')}
          confirmLabel={
            showcardConfirm.enabled
              ? t('admin.cardShowcardEnable')
              : t('admin.cardShowcardDisable')
          }
          pending={saveShowcard.isPending}
          destructive={!showcardConfirm.enabled}
          onConfirm={() => {
            const intent = JSON.stringify({
              enabled: showcardConfirm.enabled,
              scope: showcardConfirm.scope,
            })
            saveShowcard.mutate({
              enabled: showcardConfirm.enabled,
              scope: showcardConfirm.scope,
              serial: showcardConfirm.serial,
              intent,
            })
          }}
          onClose={() => {
            setShowcardConfirm(null)
            setShowcardError('')
          }}
        />
      ) : null}
    </section>
  )
}
