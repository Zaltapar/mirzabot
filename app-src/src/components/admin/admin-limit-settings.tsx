import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Gauge } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminChangeLocationLimitsSet,
  adminTestLimitsSet,
  adminUserLocationLimitReset,
} from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { parseIntegerInput } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminChangeLocationLimits, useAdminTestLimits } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

/** Largest value the limit settings endpoints accept. */
const MAX_AMOUNT = 2147483647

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

interface TestLimitConfirm {
  value: number
  serial: number
}

interface ResetConfirm {
  serial: number
}

/**
 * Limits settings section: the global test-account limit and the
 * change-location caps, plus the reset-every-user counter action. Global
 * writes are ConfirmSheet-gated with stored attempt keys so a retry of the
 * same attempt replays the same key; every control owns its mutation state,
 * inline error and pending disable, and edits clear stale errors.
 */
export function AdminLimitSettings() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const testLimits = useAdminTestLimits(true)
  const locationLimits = useAdminChangeLocationLimits(true)

  const [testInput, setTestInput] = useState('')
  const [testError, setTestError] = useState('')
  const [testConfirm, setTestConfirm] = useState<TestLimitConfirm | null>(null)
  const [freeInput, setFreeInput] = useState('')
  const [freeError, setFreeError] = useState('')
  const [allInput, setAllInput] = useState('')
  const [allError, setAllError] = useState('')
  const [resetConfirm, setResetConfirm] = useState<ResetConfirm | null>(null)
  const [resetError, setResetError] = useState('')

  const defaultLimit = testLimits.data?.default_limit
  const freeLimit = locationLimits.data?.free
  const allLimit = locationLimits.data?.all

  useEffect(() => {
    if (defaultLimit !== undefined) setTestInput(String(defaultLimit))
  }, [defaultLimit])

  useEffect(() => {
    if (freeLimit !== undefined) setFreeInput(String(freeLimit))
  }, [freeLimit])

  useEffect(() => {
    if (allLimit !== undefined) setAllInput(String(allLimit))
  }, [allLimit])

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const saveTestLimit = useMutation({
    mutationFn: (v: { value: number; serial: number; intent: string }) =>
      adminTestLimitsSet(
        v.value,
        keys.attemptKey('admin-test-default', v.serial, v.intent),
      ),
    onSuccess: (_result, v) => {
      keys.clearAttempt('admin-test-default', v.serial, v.intent)
      setTestConfirm(null)
      setTestError('')
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setTestError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const saveFree = useMutation({
    mutationFn: (value: number) => adminChangeLocationLimitsSet('free', value),
    onSuccess: () => {
      setFreeError('')
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setFreeError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const saveAll = useMutation({
    mutationFn: (value: number) => adminChangeLocationLimitsSet('all', value),
    onSuccess: () => {
      setAllError('')
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setAllError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const resetLocationLimit = useMutation({
    mutationFn: (v: { serial: number; intent: string }) =>
      adminUserLocationLimitReset(
        keys.attemptKey('admin-location-reset', v.serial, v.intent),
      ),
    onSuccess: (_result, v) => {
      keys.clearAttempt('admin-location-reset', v.serial, v.intent)
      setResetConfirm(null)
      setResetError('')
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setResetError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const parseBoundedAmount = (value: string): number | null => {
    const parsed = parseIntegerInput(value)
    if (parsed === null || parsed < 0 || parsed > MAX_AMOUNT) return null
    return parsed
  }

  const openTestConfirm = () => {
    const parsed = parseBoundedAmount(testInput)
    if (parsed === null) {
      setTestError(t('admin.invalidNumber'))
      return
    }
    setTestError('')
    haptic.selection()
    setTestConfirm({ value: parsed, serial: keys.beginAttempt('admin-test-default') })
  }

  const submitFree = () => {
    const parsed = parseBoundedAmount(freeInput)
    if (parsed === null) {
      setFreeError(t('admin.invalidNumber'))
      return
    }
    setFreeError('')
    saveFree.mutate(parsed)
  }

  const submitAll = () => {
    const parsed = parseBoundedAmount(allInput)
    if (parsed === null) {
      setAllError(t('admin.invalidNumber'))
      return
    }
    setAllError('')
    saveAll.mutate(parsed)
  }

  const openResetConfirm = () => {
    haptic.selection()
    setResetError('')
    setResetConfirm({ serial: keys.beginAttempt('admin-location-reset') })
  }

  const loading = testLimits.isPending || locationLimits.isPending
  const failed = testLimits.isError || locationLimits.isError
  const ready = testLimits.data !== undefined && locationLimits.data !== undefined

  return (
    <section className="space-y-3" data-testid="admin-limit-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Gauge className="size-4 text-brand" aria-hidden />
        {t('admin.limitSettingsTitle')}
        <HelpMark
          label={t('help.settings.limits.title')}
          title={t('help.settings.limits.title')}
        >
          {t('help.settings.limits.body')}
        </HelpMark>
      </h2>

      {loading ? (
        <ListSkeleton rows={2} />
      ) : failed ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(testLimits.error ?? locationLimits.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => {
            void testLimits.refetch()
            void locationLimits.refetch()
          }}
        />
      ) : ready ? (
        <div className="space-y-3">
          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.testLimitTitle')}</h3>
            <div className="space-y-1">
              <Label htmlFor="admin-test-default-limit">{t('admin.testLimitValue')}</Label>
              <Input
                id="admin-test-default-limit"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={testInput}
                onChange={(event) => {
                  setTestInput(event.target.value)
                  setTestError('')
                }}
              />
            </div>
            {testError && !testConfirm ? (
              <p role="alert" className="text-[11px] text-destructive">
                {testError}
              </p>
            ) : null}
            <Button
              size="sm"
              data-testid="admin-test-default-save"
              disabled={saveTestLimit.isPending}
              onClick={openTestConfirm}
            >
              {saveTestLimit.isPending ? t('common.loading') : t('common.save')}
            </Button>
          </div>

          <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.changeLocationLimitsTitle')}</h3>

            <div className="space-y-1">
              <Label htmlFor="admin-change-location-free">
                {t('admin.changeLocationFree')}
              </Label>
              <Input
                id="admin-change-location-free"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={freeInput}
                onChange={(event) => {
                  setFreeInput(event.target.value)
                  setFreeError('')
                }}
              />
              {freeError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {freeError}
                </p>
              ) : null}
              <Button
                size="sm"
                data-testid="admin-change-location-free-save"
                disabled={saveFree.isPending}
                onClick={submitFree}
              >
                {saveFree.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </div>

            <div className="space-y-1">
              <Label htmlFor="admin-change-location-all">
                {t('admin.changeLocationAll')}
              </Label>
              <Input
                id="admin-change-location-all"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={allInput}
                onChange={(event) => {
                  setAllInput(event.target.value)
                  setAllError('')
                }}
              />
              {allError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {allError}
                </p>
              ) : null}
              <Button
                size="sm"
                data-testid="admin-change-location-all-save"
                disabled={saveAll.isPending}
                onClick={submitAll}
              >
                {saveAll.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </div>

            <div className="border-t border-border pt-2">
              <Button
                variant="outline"
                size="sm"
                className="text-destructive"
                data-testid="admin-change-location-reset"
                disabled={resetLocationLimit.isPending}
                onClick={openResetConfirm}
              >
                {t('admin.locationResetButton')}
              </Button>
            </div>
          </div>
        </div>
      ) : null}

      {testConfirm ? (
        <ConfirmSheet
          title={t('admin.testLimitConfirmTitle')}
          description={testError || t('admin.testLimitDesc')}
          confirmLabel={t('admin.testLimitConfirmTitle')}
          pending={saveTestLimit.isPending}
          destructive
          onConfirm={() => {
            const intent = JSON.stringify({ value: testConfirm.value })
            saveTestLimit.mutate({
              value: testConfirm.value,
              serial: testConfirm.serial,
              intent,
            })
          }}
          onClose={() => {
            setTestConfirm(null)
            setTestError('')
          }}
        />
      ) : null}

      {resetConfirm ? (
        <ConfirmSheet
          title={t('admin.locationResetTitle')}
          description={resetError || t('admin.locationResetDesc')}
          confirmLabel={t('admin.locationResetButton')}
          pending={resetLocationLimit.isPending}
          destructive
          onConfirm={() =>
            resetLocationLimit.mutate({ serial: resetConfirm.serial, intent: 'reset-all' })
          }
          onClose={() => {
            setResetConfirm(null)
            setResetError('')
          }}
        />
      ) : null}
    </section>
  )
}
