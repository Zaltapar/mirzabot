import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Megaphone } from 'lucide-react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminBroadcastCancel,
  adminBroadcastPreview,
  adminBroadcastSend,
  adminSmartCancel,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { parseIntegerInput } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminBroadcastMeta, useAdminBroadcastStatus } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminBroadcastPreview } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/** Server values are rendered through these literal maps so every key is greppable. */
const TYPE_LABEL_KEYS: Record<string, TranslationKey> = {
  sendmessage: 'admin.broadcastType.sendmessage',
  xdaynotmessage: 'admin.broadcastType.xdaynotmessage',
  unpinmessage: 'admin.broadcastType.unpinmessage',
}

const AUDIENCE_LABEL_KEYS: Record<string, TranslationKey> = {
  all: 'admin.broadcastAudience.all',
  customer: 'admin.broadcastAudience.customer',
  nonecustomer: 'admin.broadcastAudience.nonecustomer',
}

const AGENT_LABEL_KEYS: Record<string, TranslationKey> = {
  all: 'admin.broadcastAgent.all',
  f: 'admin.broadcastAgent.f',
  n: 'admin.broadcastAgent.n',
  n2: 'admin.broadcastAgent.n2',
}

const BUTTON_LABEL_KEYS: Record<string, TranslationKey> = {
  none: 'admin.smartButton.none',
  buy: 'admin.smartButton.buy',
  start: 'admin.smartButton.start',
  usertestbtn: 'admin.smartButton.usertestbtn',
  helpbtn: 'admin.smartButton.helpbtn',
  affiliatesbtn: 'admin.smartButton.affiliatesbtn',
  addbalance: 'admin.smartButton.addbalance',
}

/** Literal dictionary key for a server value, or the raw value when unknown. */
function labelFor(labels: Record<string, TranslationKey>, value: string, t: TFunction): string {
  if (!Object.prototype.hasOwnProperty.call(labels, value)) return value
  return t(labels[value])
}

function broadcastErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'queue_busy') return t('admin.queueBusy')
    if (error.message === 'queue_failed') return t('admin.queueFailed')
    if (error.message === 'no_recipients') return t('admin.broadcastNoRecipients')
    if (error.message === 'invalid') return t('admin.broadcastInvalid')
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

interface BroadcastSendPayload {
  type: string
  audience: string
  agent: string
  panel_code: string
  days: number
  message: string
  button: string
  pin: boolean
}

type BroadcastConfirm =
  | { kind: 'send'; serial: number; intent: string; payload: BroadcastSendPayload }
  | { kind: 'cancel' | 'smart-cancel'; serial: number; intent: string }

/**
 * Message text sent for unpinmessage: the client mutation requires non-empty
 * text for every type, while the server ignores message/button/pin for unpin.
 */
const UNPIN_MESSAGE = 'unpinmessage'

/**
 * Broadcast composer: targeting form, recipient preview and the explicit
 * confirm step that queues the send, plus the live manual/smart queue card
 * with its stop buttons. Sends are keyed through stored attempt keys, so a
 * retry of the still-open confirm replays the same idempotency key and an
 * error never closes the sheet.
 */
export function AdminBroadcast() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()

  const [type, setType] = useState('sendmessage')
  const [audience, setAudience] = useState('all')
  const [agent, setAgent] = useState('all')
  const [panelCode, setPanelCode] = useState('all')
  const [days, setDays] = useState('')
  const [message, setMessage] = useState('')
  const [button, setButton] = useState('none')
  const [pin, setPin] = useState(false)
  const [preview, setPreview] = useState<AdminBroadcastPreview | null>(null)
  const [confirm, setConfirm] = useState<BroadcastConfirm | null>(null)
  const [confirmError, setConfirmError] = useState('')
  const [formError, setFormError] = useState('')

  const meta = useAdminBroadcastMeta(true)
  const status = useAdminBroadcastStatus(true)
  const metaData = meta.data
  const statusData = status.data

  const maxDays = metaData?.max_days ?? 3650
  const maxMessageLength = metaData?.max_message_length ?? 4096
  const daysValue = parseIntegerInput(days)
  const typeNeedsDays = type === 'xdaynotmessage'
  const daysValid =
    !typeNeedsDays || (daysValue !== null && daysValue >= 1 && daysValue <= maxDays)
  const messageValid = type === 'unpinmessage' || message.trim().length > 0

  const invalidateStatus = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin', 'broadcast-status'] })
  }

  const buildPayload = (): BroadcastSendPayload => ({
    type,
    audience,
    agent,
    panel_code: audience === 'customer' ? panelCode : 'all',
    days: typeNeedsDays ? (daysValue ?? 0) : 0,
    message: type === 'unpinmessage' ? UNPIN_MESSAGE : message.trim(),
    button: type === 'unpinmessage' ? 'none' : button,
    pin: type === 'unpinmessage' ? false : pin,
  })

  const previewMutation = useMutation({
    mutationFn: (payload: BroadcastSendPayload) =>
      adminBroadcastPreview({
        type: payload.type,
        audience: payload.audience,
        agent: payload.agent,
        panel_code: payload.panel_code,
        days: payload.days,
      }),
    onSuccess: (result, payload) => {
      setPreview(result)
      haptic.selection()
      setConfirmError('')
      setConfirm({
        kind: 'send',
        serial: keys.beginAttempt('broadcast-send'),
        intent: JSON.stringify(payload),
        payload,
      })
    },
    onError: (error) => {
      const errorText = broadcastErrorText(error, t)
      setFormError(errorText)
      haptic.notification('error')
      toast.error(errorText)
    },
  })

  const send = useMutation({
    mutationFn: (attempt: Extract<BroadcastConfirm, { kind: 'send' }>) =>
      adminBroadcastSend(
        attempt.payload,
        keys.attemptKey('broadcast-send', attempt.serial, attempt.intent),
      ),
    onSuccess: (_result, attempt) => {
      keys.clearAttempt('broadcast-send', attempt.serial, attempt.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setConfirm(null)
      setConfirmError('')
      invalidateStatus()
    },
    onError: (error) => {
      const errorText = broadcastErrorText(error, t)
      setConfirmError(errorText)
      haptic.notification('error')
      toast.error(errorText)
      // A failed send may mean another queue just became active: refresh the
      // status card so its stop button appears without waiting for the poll.
      invalidateStatus()
    },
  })

  const cancel = useMutation({
    mutationFn: () => adminBroadcastCancel(),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setConfirm(null)
      setConfirmError('')
      invalidateStatus()
    },
    onError: (error) => {
      const errorText = broadcastErrorText(error, t)
      setConfirmError(errorText)
      haptic.notification('error')
      toast.error(errorText)
    },
  })

  const smartCancel = useMutation({
    mutationFn: () => adminSmartCancel(),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setConfirm(null)
      setConfirmError('')
      invalidateStatus()
    },
    onError: (error) => {
      const errorText = broadcastErrorText(error, t)
      setConfirmError(errorText)
      haptic.notification('error')
      toast.error(errorText)
    },
  })

  const closeConfirm = () => {
    setConfirm(null)
    setConfirmError('')
  }

  const openStopConfirm = (kind: 'cancel' | 'smart-cancel') => {
    haptic.selection()
    setConfirmError('')
    setConfirm({ kind, serial: 0, intent: '' })
  }

  const canPreview = !previewMutation.isPending && daysValid && messageValid

  return (
    <section data-testid="admin-broadcast" className="space-y-4">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Megaphone className="size-4 text-brand" aria-hidden />
        {t('admin.broadcastTitle')}
      </h2>

      {meta.isPending ? (
        <ListSkeleton rows={3} />
      ) : meta.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(meta.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void meta.refetch()}
        />
      ) : metaData ? (
        <div className="space-y-3 rounded-2xl border border-border bg-card p-3">
          <div className="space-y-1">
            <Label htmlFor="admin-broadcast-type">{t('admin.broadcastType')}</Label>
            <select
              id="admin-broadcast-type"
              className={SELECT_CLASS}
              value={type}
              onChange={(event) => {
                setType(event.target.value)
                setFormError('')
              }}
            >
              {metaData.types.map((item) => (
                <option key={item} value={item}>
                  {labelFor(TYPE_LABEL_KEYS, item, t)}
                </option>
              ))}
            </select>
          </div>

          <div className="space-y-1">
            <Label htmlFor="admin-broadcast-audience">{t('admin.broadcastAudience')}</Label>
            <select
              id="admin-broadcast-audience"
              className={SELECT_CLASS}
              value={audience}
              onChange={(event) => {
                setAudience(event.target.value)
                setPanelCode('all')
                setFormError('')
              }}
            >
              {metaData.audiences.map((item) => (
                <option key={item} value={item}>
                  {labelFor(AUDIENCE_LABEL_KEYS, item, t)}
                </option>
              ))}
            </select>
          </div>

          <div className="space-y-1">
            <Label htmlFor="admin-broadcast-agent">{t('admin.broadcastAgent')}</Label>
            <select
              id="admin-broadcast-agent"
              className={SELECT_CLASS}
              value={agent}
              onChange={(event) => {
                setAgent(event.target.value)
                setFormError('')
              }}
            >
              {metaData.agents.map((item) => (
                <option key={item} value={item}>
                  {labelFor(AGENT_LABEL_KEYS, item, t)}
                </option>
              ))}
            </select>
          </div>

          {audience === 'customer' ? (
            <div className="space-y-1">
              <Label htmlFor="admin-broadcast-panel">{t('admin.broadcastPanel')}</Label>
              <select
                id="admin-broadcast-panel"
                className={SELECT_CLASS}
                value={panelCode}
                onChange={(event) => {
                  setPanelCode(event.target.value)
                  setFormError('')
                }}
              >
                <option value="all">{t('admin.broadcastAllPanels')}</option>
                {metaData.panels.map((panel) => (
                  <option key={panel.code} value={panel.code}>
                    {panel.name}
                  </option>
                ))}
              </select>
            </div>
          ) : null}

          {typeNeedsDays ? (
            <div className="space-y-1">
              <Label htmlFor="admin-broadcast-days">{t('admin.broadcastDays')}</Label>
              <Input
                id="admin-broadcast-days"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={days}
                onChange={(event) => {
                  setDays(event.target.value)
                  setFormError('')
                }}
              />
            </div>
          ) : null}

          {type !== 'unpinmessage' ? (
            <>
              <div className="space-y-1">
                <div className="flex items-center justify-between gap-2">
                  <Label htmlFor="admin-broadcast-message">{t('admin.broadcastMessage')}</Label>
                  <span className="text-[11px] text-muted-foreground" dir="ltr">
                    {message.length}/{maxMessageLength}
                  </span>
                </div>
                <Textarea
                  id="admin-broadcast-message"
                  maxLength={maxMessageLength}
                  value={message}
                  onChange={(event) => {
                    setMessage(event.target.value)
                    setFormError('')
                  }}
                />
              </div>

              <div className="space-y-1">
                <Label htmlFor="admin-broadcast-button">{t('admin.broadcastButton')}</Label>
                <select
                  id="admin-broadcast-button"
                  className={SELECT_CLASS}
                  value={button}
                  onChange={(event) => {
                    setButton(event.target.value)
                    setFormError('')
                  }}
                >
                  {metaData.buttons.map((item) => (
                    <option key={item} value={item}>
                      {labelFor(BUTTON_LABEL_KEYS, item, t)}
                    </option>
                  ))}
                </select>
              </div>

              <div className="flex items-center gap-2">
                <input
                  id="admin-broadcast-pin"
                  type="checkbox"
                  className="size-4 rounded border-input"
                  checked={pin}
                  onChange={(event) => {
                    setPin(event.target.checked)
                    setFormError('')
                  }}
                />
                <Label htmlFor="admin-broadcast-pin">{t('admin.broadcastPin')}</Label>
              </div>
            </>
          ) : null}

          {formError ? (
            <p role="alert" className="text-[11px] text-destructive">
              {formError}
            </p>
          ) : null}

          <Button
            className="w-full"
            data-testid="admin-broadcast-preview"
            disabled={!canPreview}
            onClick={() => {
              setFormError('')
              previewMutation.mutate(buildPayload())
            }}
          >
            {previewMutation.isPending ? t('common.loading') : t('admin.broadcastPreview')}
          </Button>
        </div>
      ) : null}

      <div
        data-testid="admin-broadcast-status"
        className="space-y-2 rounded-2xl border border-border bg-card p-3"
      >
        <p className="text-xs font-semibold">{t('admin.broadcastQueued')}</p>
        {status.isPending ? (
          <ListSkeleton rows={1} />
        ) : status.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(status.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void status.refetch()}
          />
        ) : statusData ? (
          <div className="space-y-2">
            {statusData.manual_active ? (
              <div className="space-y-1">
                <p className="text-[11px] text-muted-foreground">
                  {t('admin.broadcastActive')}
                  {' · '}
                  {labelFor(TYPE_LABEL_KEYS, statusData.manual_type, t) || '—'}
                  {' · '}
                  {t('admin.broadcastRemaining', { count: statusData.manual_remaining })}
                </p>
                <Button
                  variant="outline"
                  size="sm"
                  data-testid="admin-broadcast-cancel"
                  disabled={cancel.isPending}
                  onClick={() => openStopConfirm('cancel')}
                >
                  {t('admin.broadcastCancel')}
                </Button>
              </div>
            ) : null}

            {statusData.smart_active ? (
              <div className="space-y-1">
                <p className="text-[11px] text-muted-foreground">
                  {t('admin.broadcastSmartActive', { id: statusData.smart_rule_id })}
                  {' · '}
                  {t('admin.broadcastRemaining', { count: statusData.smart_remaining })}
                </p>
                <Button
                  variant="outline"
                  size="sm"
                  data-testid="admin-broadcast-smart-cancel"
                  disabled={smartCancel.isPending}
                  onClick={() => openStopConfirm('smart-cancel')}
                >
                  {t('admin.broadcastSmartCancel')}
                </Button>
              </div>
            ) : null}

            {!statusData.manual_active && !statusData.smart_active ? (
              <p className="text-[11px] text-muted-foreground">
                {t('admin.broadcastNothingActive')}
              </p>
            ) : null}
          </div>
        ) : null}
      </div>

      {confirm?.kind === 'send' ? (
        <ConfirmSheet
          title={t('admin.broadcastSendTitle')}
          description={confirmError || t('admin.broadcastSendDesc', { count: preview?.count ?? 0 })}
          confirmLabel={t('admin.broadcastSend')}
          pending={send.isPending}
          destructive
          onConfirm={() => send.mutate(confirm)}
          onClose={closeConfirm}
        />
      ) : null}

      {confirm?.kind === 'cancel' ? (
        <ConfirmSheet
          title={t('admin.broadcastCancelTitle')}
          description={confirmError || t('admin.broadcastCancelDesc')}
          confirmLabel={t('admin.broadcastCancelConfirm')}
          pending={cancel.isPending}
          onConfirm={() => cancel.mutate()}
          onClose={closeConfirm}
        />
      ) : null}

      {confirm?.kind === 'smart-cancel' ? (
        <ConfirmSheet
          title={t('admin.broadcastSmartCancelTitle')}
          description={confirmError || t('admin.broadcastSmartCancelDesc')}
          confirmLabel={t('admin.broadcastSmartCancelConfirm')}
          pending={smartCancel.isPending}
          onConfirm={() => smartCancel.mutate()}
          onClose={closeConfirm}
        />
      ) : null}
    </section>
  )
}
