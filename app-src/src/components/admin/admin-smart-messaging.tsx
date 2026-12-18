import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Megaphone } from 'lucide-react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminSmartRuleCreate,
  adminSmartRuleDelete,
  adminSmartRuleRun,
  adminSmartRuleToggle,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { cn } from '../../lib/cn'
import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminSmartRuleDetail, useAdminSmartRules } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminSmartRuleSummary } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/** Mirrors smart_rule_segments() in function.php. */
const SMART_SEGMENT_KEYS = [
  'newuser',
  'away',
  'active',
  'power',
  'expiring',
  'expired',
  'balance',
  'all',
  'customer',
  'nonecustomer',
] as const
type SmartSegment = (typeof SMART_SEGMENT_KEYS)[number]

/** Mirrors the button allow-list in api/miniapp.php. */
const SMART_BUTTON_KEYS = [
  'none',
  'buy',
  'start',
  'usertestbtn',
  'helpbtn',
  'affiliatesbtn',
  'addbalance',
] as const
type SmartButton = (typeof SMART_BUTTON_KEYS)[number]

/** Mirrors the frequency allow-list in api/miniapp.php. */
const SMART_FREQUENCY_KEYS = ['once', 'daily', 'weekly', 'monthly'] as const
type SmartFrequency = (typeof SMART_FREQUENCY_KEYS)[number]

/** Segments whose query takes a numeric parameter (days or purchase threshold). */
const PARAM_SEGMENT_KEYS: readonly SmartSegment[] = ['away', 'active', 'power']

const SEGMENT_LABEL_KEYS: Record<SmartSegment, TranslationKey> = {
  newuser: 'admin.smartSegment.newuser',
  away: 'admin.smartSegment.away',
  active: 'admin.smartSegment.active',
  power: 'admin.smartSegment.power',
  expiring: 'admin.smartSegment.expiring',
  expired: 'admin.smartSegment.expired',
  balance: 'admin.smartSegment.balance',
  all: 'admin.smartSegment.all',
  customer: 'admin.smartSegment.customer',
  nonecustomer: 'admin.smartSegment.nonecustomer',
}

const BUTTON_LABEL_KEYS: Record<SmartButton, TranslationKey> = {
  none: 'admin.smartButton.none',
  buy: 'admin.smartButton.buy',
  start: 'admin.smartButton.start',
  usertestbtn: 'admin.smartButton.usertestbtn',
  helpbtn: 'admin.smartButton.helpbtn',
  affiliatesbtn: 'admin.smartButton.affiliatesbtn',
  addbalance: 'admin.smartButton.addbalance',
}

const FREQUENCY_LABEL_KEYS: Record<SmartFrequency, TranslationKey> = {
  once: 'admin.smartFrequency.once',
  daily: 'admin.smartFrequency.daily',
  weekly: 'admin.smartFrequency.weekly',
  monthly: 'admin.smartFrequency.monthly',
}

/** Literal dictionary key for a server value, or the raw value when unknown. */
function labelFor<K extends string>(
  labels: Record<K, TranslationKey>,
  value: string,
  t: TFunction,
): string {
  if (!Object.prototype.hasOwnProperty.call(labels, value)) return value
  return t(labels[value as K])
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

function smartErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'not_found') return t('admin.notFound')
    if (error.message === 'already_deleted') return t('admin.alreadyDeleted')
    if (error.message === 'queue_busy') return t('admin.queueBusy')
    if (error.message === 'queue_failed') return t('admin.queueFailed')
  }
  return apiErrorMessage(error, t)
}

type SmartConfirmKind = 'run' | 'delete'

interface SmartConfirm {
  kind: SmartConfirmKind
  rule: AdminSmartRuleSummary
  serial: number
  intent: string
}

/**
 * Smart messaging settings: rule list, create sheet and the rule detail
 * sheet with toggle/run/delete controls. Run and delete are ConfirmSheet
 * gated with stored attempt keys, so retrying the still-open sheet replays
 * the same key and errors never close the sheet.
 */
export function AdminSmartMessaging() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()

  const [createOpen, setCreateOpen] = useState(false)
  const [segment, setSegment] = useState<SmartSegment>('newuser')
  const [param, setParam] = useState('')
  const [message, setMessage] = useState('')
  const [button, setButton] = useState<SmartButton>('none')
  const [frequency, setFrequency] = useState<SmartFrequency>('once')
  const [createError, setCreateError] = useState('')
  const [selectedId, setSelectedId] = useState(0)
  const [toggleError, setToggleError] = useState('')
  const [confirm, setConfirm] = useState<SmartConfirm | null>(null)
  const [confirmError, setConfirmError] = useState('')

  const rules = useAdminSmartRules(true)
  const rows = rules.data?.items ?? []
  const detail = useAdminSmartRuleDetail(selectedId > 0, selectedId)
  const selectedRule = detail.data

  const invalidateSmart = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin', 'smart-rules'] })
    void queryClient.invalidateQueries({ queryKey: ['admin', 'smart-rule'] })
  }

  const create = useMutation({
    mutationFn: () =>
      adminSmartRuleCreate({
        segment,
        segment_param: PARAM_SEGMENT_KEYS.includes(segment)
          ? (parseIntegerInput(param) ?? 0)
          : 0,
        message: message.trim(),
        button,
        frequency,
      }),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setCreateOpen(false)
      setCreateError('')
      setSegment('newuser')
      setParam('')
      setMessage('')
      setButton('none')
      setFrequency('once')
      invalidateSmart()
    },
    onError: (error) => {
      const errorText = smartErrorText(error, t)
      setCreateError(errorText)
      haptic.notification('error')
      toast.error(errorText)
    },
  })

  const toggle = useMutation({
    mutationFn: (rule: AdminSmartRuleSummary) => adminSmartRuleToggle(rule.id, !rule.active),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setToggleError('')
      invalidateSmart()
    },
    onError: (error) => {
      const errorText = smartErrorText(error, t)
      setToggleError(errorText)
      haptic.notification('error')
      toast.error(errorText)
    },
  })

  const run = useMutation({
    mutationFn: (attempt: SmartConfirm) =>
      adminSmartRuleRun(
        attempt.rule.id,
        keys.attemptKey('smart-run', attempt.serial, attempt.intent),
      ),
    onSuccess: (_result, attempt) => {
      keys.clearAttempt('smart-run', attempt.serial, attempt.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateSmart()
      setConfirm(null)
      setConfirmError('')
    },
    onError: (error) => {
      const errorText = smartErrorText(error, t)
      setConfirmError(errorText)
      haptic.notification('error')
      toast.error(errorText)
    },
  })

  const remove = useMutation({
    mutationFn: (attempt: SmartConfirm) =>
      adminSmartRuleDelete(
        attempt.rule.id,
        keys.attemptKey('smart-delete', attempt.serial, attempt.intent),
      ),
    onSuccess: (_result, attempt) => {
      keys.clearAttempt('smart-delete', attempt.serial, attempt.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      closeDetail()
      invalidateSmart()
      setConfirm(null)
      setConfirmError('')
    },
    onError: (error) => {
      const errorText = smartErrorText(error, t)
      setConfirmError(errorText)
      haptic.notification('error')
      toast.error(errorText)
    },
  })

  const openCreate = () => {
    haptic.selection()
    setCreateError('')
    setCreateOpen(true)
  }

  const openDetail = (ruleId: number) => {
    haptic.selection()
    setToggleError('')
    setSelectedId(ruleId)
  }

  const closeDetail = () => {
    setSelectedId(0)
    setToggleError('')
  }

  const closeConfirm = () => {
    setConfirm(null)
    setConfirmError('')
  }

  const openConfirm = (kind: SmartConfirmKind, rule: AdminSmartRuleSummary) => {
    haptic.selection()
    setConfirmError('')
    const serial =
      kind === 'run' ? keys.beginAttempt('smart-run') : keys.beginAttempt('smart-delete')
    setConfirm({ kind, rule, serial, intent: JSON.stringify({ rule_id: rule.id }) })
  }

  return (
    <section data-testid="admin-smart-messaging" className="space-y-4">
      <div className="flex items-center justify-between gap-2">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Megaphone className="size-4 text-brand" aria-hidden />
          {t('admin.smartMessagingTitle')}
        </h2>
        <Button size="sm" onClick={openCreate}>
          {t('admin.smartCreate')}
        </Button>
      </div>

      {rules.isPending ? (
        <ListSkeleton rows={3} />
      ) : rules.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(rules.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void rules.refetch()}
        />
      ) : rows.length === 0 ? (
        <p className="text-[11px] text-muted-foreground">{t('admin.smartRulesEmpty')}</p>
      ) : (
        <ul className="space-y-2">
          {rows.map((rule) => (
            <li key={rule.id}>
              <button
                type="button"
                data-testid={`admin-smart-rule-${rule.id}`}
                onClick={() => openDetail(rule.id)}
                className="flex w-full items-center justify-between gap-2 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted/40"
              >
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-semibold">
                    {labelFor(SEGMENT_LABEL_KEYS, rule.segment, t)}
                    {rule.segment_param > 0 ? ` (${rule.segment_param})` : ''}
                  </span>
                  <span className="mt-0.5 block truncate text-[11px] text-muted-foreground">
                    {labelFor(FREQUENCY_LABEL_KEYS, rule.frequency, t)}
                    {' · '}
                    {rule.last_run > 0 ? formatUnixDate(rule.last_run, lang) : '—'}
                  </span>
                </span>
                <span
                  className={cn(
                    'shrink-0 rounded-full px-2 py-0.5 text-[11px]',
                    rule.active
                      ? 'bg-primary/10 text-primary'
                      : 'bg-muted text-muted-foreground',
                  )}
                >
                  {rule.active ? t('admin.smartActive') : t('admin.smartInactive')}
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}

      {createOpen ? (
        <Sheet
          open
          onClose={() => {
            setCreateOpen(false)
            setCreateError('')
          }}
          canClose={!create.isPending}
          title={t('admin.smartCreate')}
          footer={
            <Button
              className="w-full"
              data-testid="admin-smart-create"
              disabled={!message.trim() || create.isPending}
              onClick={() => {
                setCreateError('')
                create.mutate()
              }}
            >
              {create.isPending ? t('common.loading') : t('admin.smartCreate')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-smart-segment">{t('admin.smartSegment')}</Label>
              <select
                id="admin-smart-segment"
                className={SELECT_CLASS}
                value={segment}
                onChange={(event) => {
                  setSegment(event.target.value as SmartSegment)
                  setParam('')
                  setCreateError('')
                }}
              >
                {SMART_SEGMENT_KEYS.map((item) => (
                  <option key={item} value={item}>
                    {t(SEGMENT_LABEL_KEYS[item])}
                  </option>
                ))}
              </select>
            </div>

            {PARAM_SEGMENT_KEYS.includes(segment) ? (
              <div className="space-y-1">
                <Label htmlFor="admin-smart-param">{t('admin.smartSegmentParam')}</Label>
                <Input
                  id="admin-smart-param"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={param}
                  onChange={(event) => {
                    setParam(event.target.value)
                    setCreateError('')
                  }}
                />
              </div>
            ) : null}

            <div className="space-y-1">
              <Label htmlFor="admin-smart-message">{t('admin.smartMessage')}</Label>
              <Textarea
                id="admin-smart-message"
                value={message}
                onChange={(event) => {
                  setMessage(event.target.value)
                  setCreateError('')
                }}
              />
            </div>

            <div className="space-y-1">
              <Label htmlFor="admin-smart-button">{t('admin.smartButton')}</Label>
              <select
                id="admin-smart-button"
                className={SELECT_CLASS}
                value={button}
                onChange={(event) => {
                  setButton(event.target.value as SmartButton)
                  setCreateError('')
                }}
              >
                {SMART_BUTTON_KEYS.map((item) => (
                  <option key={item} value={item}>
                    {t(BUTTON_LABEL_KEYS[item])}
                  </option>
                ))}
              </select>
            </div>

            <div className="space-y-1">
              <Label htmlFor="admin-smart-frequency">{t('admin.smartFrequency')}</Label>
              <select
                id="admin-smart-frequency"
                className={SELECT_CLASS}
                value={frequency}
                onChange={(event) => {
                  setFrequency(event.target.value as SmartFrequency)
                  setCreateError('')
                }}
              >
                {SMART_FREQUENCY_KEYS.map((item) => (
                  <option key={item} value={item}>
                    {t(FREQUENCY_LABEL_KEYS[item])}
                  </option>
                ))}
              </select>
            </div>

            {createError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {createError}
              </p>
            ) : null}
          </div>
        </Sheet>
      ) : null}

      {selectedId > 0 ? (
        <Sheet
          open
          onClose={closeDetail}
          canClose={!toggle.isPending}
          title={selectedRule?.title ?? t('admin.smartMessagingTitle')}
          footer={
            selectedRule && !detail.isError ? (
              <div className="flex flex-col gap-2">
                <div className="flex gap-2">
                  <Button
                    variant="outline"
                    className="flex-1"
                    data-testid={`admin-smart-toggle-${selectedId}`}
                    disabled={toggle.isPending}
                    onClick={() => {
                      setToggleError('')
                      toggle.mutate(selectedRule)
                    }}
                  >
                    {toggle.isPending ? t('common.loading') : t('admin.smartToggle')}
                  </Button>
                  <Button
                    className="flex-1"
                    data-testid={`admin-smart-run-${selectedId}`}
                    disabled={run.isPending}
                    onClick={() => openConfirm('run', selectedRule)}
                  >
                    {t('admin.smartRun')}
                  </Button>
                </div>
                <Button
                  variant="outline"
                  className="text-destructive"
                  data-testid={`admin-smart-delete-${selectedId}`}
                  disabled={remove.isPending}
                  onClick={() => openConfirm('delete', selectedRule)}
                >
                  {t('admin.smartDelete')}
                </Button>
              </div>
            ) : undefined
          }
        >
          {detail.isPending ? (
            <ListSkeleton rows={2} />
          ) : detail.isError ? (
            <ErrorState
              title={t('errors.title')}
              message={apiErrorMessage(detail.error, t)}
              retryLabel={t('common.retry')}
              onRetry={() => void detail.refetch()}
            />
          ) : selectedRule ? (
            <div className="space-y-3">
              <p className="whitespace-pre-wrap rounded-xl border border-border bg-muted/40 p-3 text-xs leading-6">
                {selectedRule.message}
              </p>
              <dl className="grid grid-cols-2 gap-2 text-[11px]">
                <div className="space-y-0.5">
                  <dt className="text-muted-foreground">{t('admin.smartButton')}</dt>
                  <dd className="font-medium">
                    {labelFor(BUTTON_LABEL_KEYS, selectedRule.button, t)}
                  </dd>
                </div>
                <div className="space-y-0.5">
                  <dt className="text-muted-foreground">{t('admin.smartFrequency')}</dt>
                  <dd className="font-medium">
                    {labelFor(FREQUENCY_LABEL_KEYS, selectedRule.frequency, t)}
                  </dd>
                </div>
                <div className="space-y-0.5">
                  <dt className="text-muted-foreground">{t('admin.smartTargets')}</dt>
                  <dd className="font-medium">{formatNumber(selectedRule.targets, lang)}</dd>
                </div>
                <div className="space-y-0.5">
                  <dt className="text-muted-foreground">{t('admin.smartSentRecent')}</dt>
                  <dd className="font-medium">
                    {formatNumber(selectedRule.sent_recent, lang)}
                  </dd>
                </div>
                <div className="space-y-0.5">
                  <dt className="text-muted-foreground">{t('admin.smartSentTotal')}</dt>
                  <dd className="font-medium">{formatNumber(selectedRule.sent_total, lang)}</dd>
                </div>
                <div className="space-y-0.5">
                  <dt className="text-muted-foreground">{t('admin.smartLastRun')}</dt>
                  <dd className="font-medium">
                    {selectedRule.last_run > 0
                      ? formatUnixDate(selectedRule.last_run, lang)
                      : '—'}
                  </dd>
                </div>
              </dl>
              {toggleError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {toggleError}
                </p>
              ) : null}
            </div>
          ) : null}
        </Sheet>
      ) : null}

      {confirm?.kind === 'run' ? (
        <ConfirmSheet
          title={t('admin.smartRunTitle')}
          description={
            confirmError ||
            (selectedRule && selectedRule.targets === 0
              ? t('admin.smartRunNoTargets')
              : t('admin.smartRunDesc'))
          }
          confirmLabel={t('admin.smartRun')}
          pending={run.isPending}
          onConfirm={() => run.mutate(confirm)}
          onClose={closeConfirm}
        />
      ) : null}

      {confirm?.kind === 'delete' ? (
        <ConfirmSheet
          title={t('admin.smartDeleteTitle')}
          description={confirmError || t('admin.smartDeleteDesc')}
          confirmLabel={t('admin.smartDelete')}
          pending={remove.isPending}
          destructive
          onConfirm={() => remove.mutate(confirm)}
          onClose={closeConfirm}
        />
      ) : null}
    </section>
  )
}
