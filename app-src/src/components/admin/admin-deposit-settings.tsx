import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Wallet } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminDepositSettingsSet } from '../../lib/admin-actions'
import { cn } from '../../lib/cn'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { useAdminDepositSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminDepositLimitKey, AdminDepositRole } from '../../lib/types'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/** Largest amount the deposit settings endpoint accepts. */
const MAX_AMOUNT = 2147483647

const LIMIT_KEYS: readonly AdminDepositLimitKey[] = [
  'daily_limit',
  'wallet_limit',
  'balance_min',
  'balance_max',
]

const DEPOSIT_ROLES: readonly AdminDepositRole[] = ['f', 'n', 'n2', 'allusers']

const LIMIT_LABEL_KEYS: Record<AdminDepositLimitKey, TranslationKey> = {
  daily_limit: 'admin.depositLimit.daily_limit',
  wallet_limit: 'admin.depositLimit.wallet_limit',
  balance_min: 'admin.depositLimit.balance_min',
  balance_max: 'admin.depositLimit.balance_max',
}

const ROLE_LABEL_KEYS: Record<AdminDepositRole, TranslationKey> = {
  f: 'admin.depositRole.f',
  n: 'admin.depositRole.n',
  n2: 'admin.depositRole.n2',
  allusers: 'admin.depositRole.allusers',
}

/**
 * Deposit settings section: auto-confirm switch, its max/minutes bounds, the
 * auto-confirm exclusion list and the per-role deposit limit table/editor.
 * Every control owns its mutation state and inline error, and all writes
 * refresh the admin cache on success and failure.
 */
export function AdminDepositSettings() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const deposit = useAdminDepositSettings(true)

  const [toggleError, setToggleError] = useState('')
  const [maxInput, setMaxInput] = useState('')
  const [maxError, setMaxError] = useState('')
  const [minutesInput, setMinutesInput] = useState('')
  const [minutesError, setMinutesError] = useState('')
  const [exclusionInput, setExclusionInput] = useState('')
  const [exclusionError, setExclusionError] = useState('')
  const [limitEditor, setLimitEditor] = useState<{
    limitKey: AdminDepositLimitKey
    limitRole: AdminDepositRole
    amountInput: string
  }>({ limitKey: 'daily_limit', limitRole: 'f', amountInput: '' })
  const [limitError, setLimitError] = useState('')

  const data = deposit.data
  const autoconfirmMax = data?.autoconfirm_max
  const autoconfirmMinutes = data?.autoconfirm_minutes

  useEffect(() => {
    if (autoconfirmMax !== undefined) setMaxInput(String(autoconfirmMax))
  }, [autoconfirmMax])

  useEffect(() => {
    if (autoconfirmMinutes !== undefined) setMinutesInput(String(autoconfirmMinutes))
  }, [autoconfirmMinutes])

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

  const saveToggle = useMutation({
    mutationFn: (enabled: boolean) =>
      adminDepositSettingsSet('autoconfirm_cart', enabled),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setToggleError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setToggleError),
  })

  const saveMax = useMutation({
    mutationFn: (amount: number) => adminDepositSettingsSet('autoconfirm_max', amount),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setMaxError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setMaxError),
  })

  const saveMinutes = useMutation({
    mutationFn: (amount: number) =>
      adminDepositSettingsSet('autoconfirm_minutes', amount),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setMinutesError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setMinutesError),
  })

  const addExclusion = useMutation({
    mutationFn: () => adminDepositSettingsSet('exclusion_add', exclusionInput.trim()),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setExclusionInput('')
      setExclusionError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setExclusionError),
  })

  const removeExclusion = useMutation({
    mutationFn: (id: string) => adminDepositSettingsSet('exclusion_remove', id),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setExclusionError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setExclusionError),
  })

  const saveLimit = useMutation({
    mutationFn: (amount: number) =>
      adminDepositSettingsSet(limitEditor.limitKey, amount, limitEditor.limitRole),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setLimitError('')
      invalidateAdmin()
    },
    onError: (error) => failWith(error, setLimitError),
  })

  const parseBoundedAmount = (value: string): number | null => {
    const parsed = parseIntegerInput(value)
    if (parsed === null || parsed < 0 || parsed > MAX_AMOUNT) return null
    return parsed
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

  const submitMinutes = () => {
    const parsed = parseBoundedAmount(minutesInput)
    if (parsed === null) {
      setMinutesError(t('admin.invalidNumber'))
      return
    }
    setMinutesError('')
    saveMinutes.mutate(parsed)
  }

  const submitLimit = () => {
    const parsed = parseBoundedAmount(limitEditor.amountInput)
    if (parsed === null) {
      setLimitError(t('admin.invalidNumber'))
      return
    }
    setLimitError('')
    saveLimit.mutate(parsed)
  }

  const togglePending = saveToggle.isPending

  return (
    <section className="space-y-3" data-testid="admin-deposit-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Wallet className="size-4 text-brand" aria-hidden />
        {t('admin.depositSettingsTitle')}
        <HelpMark
          label={t('help.settings.deposit.title')}
          title={t('help.settings.deposit.title')}
        >
          {t('help.settings.deposit.body')}
        </HelpMark>
      </h2>

      {deposit.isPending ? (
        <ListSkeleton rows={3} />
      ) : deposit.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(deposit.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void deposit.refetch()}
        />
      ) : data ? (
        <div className="space-y-3">
          <div className="rounded-2xl border border-border bg-card p-3 shadow-sm">
            <div className="flex items-center justify-between gap-3">
              <span className="min-w-0 flex-1 text-xs">
                {t('admin.depositSetting.autoconfirm_cart')}
              </span>
              <button
                type="button"
                role="switch"
                aria-checked={data.autoconfirm_cart}
                aria-label={t('admin.depositSetting.autoconfirm_cart')}
                aria-busy={togglePending || undefined}
                data-testid="admin-deposit-setting-autoconfirm_cart"
                disabled={togglePending}
                onClick={() => {
                  haptic.selection()
                  setToggleError('')
                  saveToggle.mutate(!data.autoconfirm_cart)
                }}
                className="inline-flex min-h-11 shrink-0 items-center disabled:opacity-50"
              >
                <span
                  className={cn(
                    'relative h-7 w-12 shrink-0 rounded-full transition-colors',
                    data.autoconfirm_cart ? 'bg-primary' : 'bg-muted',
                  )}
                >
                  <span
                    className={cn(
                      'absolute top-1/2 size-6 -translate-y-1/2 rounded-full shadow transition-all',
                      togglePending && 'animate-pulse',
                      data.autoconfirm_cart
                        ? 'bg-primary-foreground start-[calc(100%-1.75rem)]'
                        : 'bg-white start-1',
                    )}
                  />
                </span>
              </button>
            </div>
            {toggleError ? (
              <p role="alert" className="mt-1 text-[11px] text-destructive">
                {toggleError}
              </p>
            ) : null}
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <Label htmlFor="admin-deposit-autoconfirm-max">
              {t('admin.depositSetting.autoconfirm_max')}
            </Label>
            <Input
              id="admin-deposit-autoconfirm-max"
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
              id="admin-deposit-autoconfirm-max-save"
              size="sm"
              data-testid="admin-deposit-autoconfirm-max-save"
              disabled={saveMax.isPending}
              onClick={submitMax}
            >
              {saveMax.isPending ? t('common.loading') : t('common.save')}
            </Button>
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <Label htmlFor="admin-deposit-minutes">
              {t('admin.depositSetting.autoconfirm_minutes')}
            </Label>
            <Input
              id="admin-deposit-minutes"
              inputMode="numeric"
              autoComplete="off"
              value={minutesInput}
              onChange={(event) => {
                setMinutesInput(event.target.value)
                setMinutesError('')
              }}
            />
            {minutesError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {minutesError}
              </p>
            ) : null}
            <Button
              size="sm"
              data-testid="admin-deposit-minutes-save"
              disabled={saveMinutes.isPending}
              onClick={submitMinutes}
            >
              {saveMinutes.isPending ? t('common.loading') : t('common.save')}
            </Button>
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.depositExclusionsTitle')}</h3>
            <div className="space-y-1">
              <Label htmlFor="admin-deposit-exclusion-id">
                {t('admin.depositExclusionPlaceholder')}
              </Label>
              <Input
                id="admin-deposit-exclusion-id"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                placeholder={t('admin.depositExclusionPlaceholder')}
                value={exclusionInput}
                onChange={(event) => {
                  setExclusionInput(event.target.value)
                  setExclusionError('')
                }}
              />
            </div>
            {exclusionError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {exclusionError}
              </p>
            ) : null}
            <Button
              size="sm"
              data-testid="admin-deposit-exclusion-add"
              disabled={!exclusionInput.trim() || addExclusion.isPending}
              onClick={() => {
                setExclusionError('')
                addExclusion.mutate()
              }}
            >
              {addExclusion.isPending ? t('common.loading') : t('admin.depositExclusionAdd')}
            </Button>
            {data.excluded_user_ids.length === 0 ? (
              <p className="text-[11px] text-muted-foreground">
                {t('admin.depositExclusionsEmpty')}
              </p>
            ) : (
              <ul className="divide-y divide-border">
                {data.excluded_user_ids.map((id) => (
                  <li
                    key={id}
                    data-testid="admin-deposit-exclusion-row"
                    className="flex items-center justify-between gap-2 py-2"
                  >
                    <span dir="ltr" className="truncate font-mono text-xs">
                      {id}
                    </span>
                    <Button
                      variant="outline"
                      size="sm"
                      className="shrink-0 text-destructive"
                      data-testid={`admin-deposit-exclusion-remove-${id}`}
                      aria-label={t('admin.depositExclusionRemove')}
                      disabled={removeExclusion.isPending}
                      onClick={() => {
                        setExclusionError('')
                        removeExclusion.mutate(id)
                      }}
                    >
                      {t('admin.depositExclusionRemove')}
                    </Button>
                  </li>
                ))}
              </ul>
            )}
          </div>

          <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.depositLimitsTitle')}</h3>
            <div className="overflow-x-auto">
              <table className="w-full text-[11px]">
                <thead>
                  <tr>
                    <th />
                    {DEPOSIT_ROLES.map((role) => (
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
                  {LIMIT_KEYS.map((key) => (
                    <tr key={key}>
                      <th className="px-1 py-1 text-start font-medium text-muted-foreground">
                        {t(LIMIT_LABEL_KEYS[key])}
                      </th>
                      {DEPOSIT_ROLES.map((role) => (
                        <td
                          key={role}
                          data-testid={`admin-deposit-limit-value-${key}-${role}`}
                          className="px-1 py-1"
                        >
                          {formatNumber(data[key][role], lang)}
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="grid gap-2 sm:grid-cols-2">
              <div className="space-y-1">
                <Label htmlFor="admin-deposit-limit-key">{t('admin.depositLimitKey')}</Label>
                <select
                  id="admin-deposit-limit-key"
                  className={SELECT_CLASS}
                  value={limitEditor.limitKey}
                  onChange={(event) => {
                    const limitKey = event.target.value as AdminDepositLimitKey
                    setLimitEditor((previous) => ({ ...previous, limitKey }))
                    setLimitError('')
                  }}
                >
                  {LIMIT_KEYS.map((key) => (
                    <option key={key} value={key}>
                      {t(LIMIT_LABEL_KEYS[key])}
                    </option>
                  ))}
                </select>
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-deposit-limit-role">{t('admin.depositLimitRole')}</Label>
                <select
                  id="admin-deposit-limit-role"
                  className={SELECT_CLASS}
                  value={limitEditor.limitRole}
                  onChange={(event) => {
                    const limitRole = event.target.value as AdminDepositRole
                    setLimitEditor((previous) => ({ ...previous, limitRole }))
                    setLimitError('')
                  }}
                >
                  {DEPOSIT_ROLES.map((role) => (
                    <option key={role} value={role}>
                      {t(ROLE_LABEL_KEYS[role])}
                    </option>
                  ))}
                </select>
              </div>
              <div className="space-y-1 sm:col-span-2">
                <Label htmlFor="admin-deposit-limit-value">
                  {t('admin.depositLimitValue')}
                </Label>
                <Input
                  id="admin-deposit-limit-value"
                  inputMode="numeric"
                  autoComplete="off"
                  value={limitEditor.amountInput}
                  onChange={(event) => {
                    const amountInput = event.target.value
                    setLimitEditor((previous) => ({ ...previous, amountInput }))
                    setLimitError('')
                  }}
                />
              </div>
            </div>
            {limitError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {limitError}
              </p>
            ) : null}
            <Button
              size="sm"
              data-testid="admin-deposit-limit-save"
              disabled={saveLimit.isPending}
              onClick={submitLimit}
            >
              {saveLimit.isPending ? t('common.loading') : t('common.save')}
            </Button>
          </div>
        </div>
      ) : null}
    </section>
  )
}
