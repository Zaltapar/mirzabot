import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useRef, useState, type ReactNode } from 'react'
import { toast } from 'sonner'

import {
  adminBalanceManualCredit,
  adminUserAffiliatesRemove,
  adminUserBalanceAdjust,
  adminUserBlock,
  adminUserCardVisibility,
  adminUserChannelExempt,
  adminUserConfirmPhone,
  adminUserHidePanel,
  adminUserLocationLimit,
  adminUserSendMessage,
  adminUserTestLimit,
  adminUserVerify,
  type AdminBalanceDirection,
} from '../../lib/admin-actions'
import { formatGregorianDate, formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, formatToman, parseAmount, parseIntegerInput } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import {
  queryKeys,
  useAdminUserBalanceLog,
  useAdminUserDetail,
  useAdminUserPayments,
} from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'
import { AdminUserTransfer } from './admin-user-transfer'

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

function InfoRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-border py-2 text-sm last:border-b-0">
      <span className="shrink-0 text-muted-foreground">{label}</span>
      <span className="min-w-0 truncate text-end font-medium">{children}</span>
    </div>
  )
}

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

type FormKind =
  | 'balanceAdjust'
  | 'manualCredit'
  | 'locationLimit'
  | 'testLimit'
  | 'hidePanel'
  | 'sendMessage'

type ConfirmState =
  | {
      kind: 'balanceAdjust'
      serial: number
      direction: AdminBalanceDirection
      amount: number
      reason: string
    }
  | { kind: 'manualCredit'; serial: number; amount: number; reason: string }
  | { kind: 'block'; serial: number; block: boolean }
  | { kind: 'verify'; serial: number; verified: boolean }
  | { kind: 'confirmPhone'; serial: number }
  | { kind: 'affiliatesRemove'; serial: number }
  | { kind: 'hidePanel'; serial: number; hidden: boolean; panelName: string }
  | { kind: 'cardVisibility'; serial: number; enabled: boolean }
  | { kind: 'channelExempt'; serial: number }

const FORM_SLOTS: Record<FormKind, string> = {
  balanceAdjust: 'user-balance-adjust',
  manualCredit: 'user-manual-credit',
  locationLimit: 'user-location-limit',
  testLimit: 'user-test-limit',
  hidePanel: 'user-hide-panel',
  sendMessage: 'user-send-message',
}

/**
 * Admin user detail sheet: identity/balance fields, payments and balance
 * log, and every Phase 1 user operation. Money-moving and destructive ops
 * are ConfirmSheet-gated; on error the sheet stays open so the same
 * attempt (same stored idempotency key) can be retried.
 */
export function AdminUserDetailSheet({
  targetUserId,
  onClose,
}: {
  targetUserId: string | null
  onClose: () => void
}) {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const enabled = targetUserId !== null && targetUserId.length > 0
  const detail = useAdminUserDetail(enabled, targetUserId ?? '')
  const payments = useAdminUserPayments(enabled, targetUserId ?? '', 1, 10)
  const balanceLog = useAdminUserBalanceLog(enabled, targetUserId ?? '', 1, 10)

  const [formKind, setFormKind] = useState<FormKind | null>(null)
  const [formSerial, setFormSerial] = useState(0)
  const [confirm, setConfirm] = useState<ConfirmState | null>(null)

  const [balanceDirection, setBalanceDirection] = useState<AdminBalanceDirection>('add')
  const [balanceAmount, setBalanceAmount] = useState('')
  const [balanceReason, setBalanceReason] = useState('')
  const [manualAmount, setManualAmount] = useState('')
  const [manualReason, setManualReason] = useState('')
  const [locationLimitInput, setLocationLimitInput] = useState('')
  const [testLimitInput, setTestLimitInput] = useState('')
  const [hidePanelName, setHidePanelName] = useState('')
  const [hideHidden, setHideHidden] = useState(true)
  const [messageText, setMessageText] = useState('')

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(apiErrorMessage(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
    void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
  }

  const finishSuccess = (slot: string, serial: number, intent: string) => {
    keys.clearAttempt(slot, serial, intent)
    haptic.notification('success')
    toast.success(t('admin.operationDone'))
    invalidateAdmin()
    setConfirm(null)
    setFormKind(null)
  }

  const balanceAdjust = useMutation({
    mutationFn: (v: {
      serial: number
      intent: string
      targetUserId: string
      direction: AdminBalanceDirection
      amount: number
      reason: string
    }) =>
      adminUserBalanceAdjust(v.targetUserId, v.direction, v.amount, v.reason, keys.attemptKey('user-balance-adjust', v.serial, v.intent)),
    onSuccess: (_data, v) => finishSuccess('user-balance-adjust', v.serial, v.intent),
    onError: showError,
  })

  const manualCredit = useMutation({
    mutationFn: (v: {
      serial: number
      intent: string
      targetUserId: string
      amount: number
      reason: string
    }) =>
      adminBalanceManualCredit(
        v.targetUserId,
        v.amount,
        v.reason,
        keys.attemptKey('user-manual-credit', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-manual-credit', v.serial, v.intent),
    onError: showError,
  })

  const blockUser = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string; block: boolean }) =>
      adminUserBlock(
        v.targetUserId,
        v.block,
        keys.attemptKey('user-block', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-block', v.serial, v.intent),
    onError: showError,
  })

  const verifyUser = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string; verified: boolean }) =>
      adminUserVerify(
        v.targetUserId,
        v.verified,
        keys.attemptKey('user-verify', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-verify', v.serial, v.intent),
    onError: showError,
  })

  const confirmPhone = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string }) =>
      adminUserConfirmPhone(
        v.targetUserId,
        keys.attemptKey('user-confirm-phone', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-confirm-phone', v.serial, v.intent),
    onError: showError,
  })

  const affiliatesRemove = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string }) =>
      adminUserAffiliatesRemove(
        v.targetUserId,
        keys.attemptKey('user-affiliates-remove', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-affiliates-remove', v.serial, v.intent),
    onError: showError,
  })

  const locationLimit = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string; limit: number }) =>
      adminUserLocationLimit(
        v.targetUserId,
        v.limit,
        keys.attemptKey('user-location-limit', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-location-limit', v.serial, v.intent),
    onError: showError,
  })

  const testLimit = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string; limit: number }) =>
      adminUserTestLimit(
        v.targetUserId,
        v.limit,
        keys.attemptKey('user-test-limit', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-test-limit', v.serial, v.intent),
    onError: showError,
  })

  const hidePanel = useMutation({
    mutationFn: (v: {
      serial: number
      intent: string
      targetUserId: string
      hidden: boolean
      panelName: string
    }) =>
      adminUserHidePanel(
        v.targetUserId,
        v.hidden,
        v.panelName,
        keys.attemptKey('user-hide-panel', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-hide-panel', v.serial, v.intent),
    onError: showError,
  })

  const cardVisibility = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string; enabled: boolean }) =>
      adminUserCardVisibility(
        v.targetUserId,
        v.enabled,
        keys.attemptKey('user-card-visibility', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-card-visibility', v.serial, v.intent),
    onError: showError,
  })

  const sendMessage = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string; text: string }) =>
      adminUserSendMessage(
        v.targetUserId,
        v.text,
        keys.attemptKey('user-send-message', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('user-send-message', v.serial, v.intent),
    onError: showError,
  })

  const channelExempt = useMutation({
    mutationFn: (v: { serial: number; intent: string; targetUserId: string }) =>
      adminUserChannelExempt(
        v.targetUserId,
        keys.attemptKey('user-channel-exempt', v.serial, v.intent),
      ),
    onSuccess: (data, v) => {
      keys.clearAttempt('user-channel-exempt', v.serial, v.intent)
      haptic.notification('success')
      toast.success(
        data?.changed === false ? t('admin.channelAlreadyExempt') : t('admin.operationDone'),
      )
      invalidateAdmin()
      setConfirm(null)
    },
    onError: showError,
  })

  const openForm = (kind: FormKind) => {
    haptic.selection()
    setFormSerial(keys.beginAttempt(FORM_SLOTS[kind]))
    if (kind === 'balanceAdjust') {
      setBalanceDirection('add')
      setBalanceAmount('')
      setBalanceReason('')
    } else if (kind === 'manualCredit') {
      setManualAmount('')
      setManualReason('')
    } else if (kind === 'locationLimit') {
      setLocationLimitInput(
        detail.data ? String(detail.data.limitchangeloc ?? 0) : '',
      )
    } else if (kind === 'testLimit') {
      setTestLimitInput(
        detail.data ? String(detail.data.limit_usertest ?? 0) : '',
      )
    } else if (kind === 'hidePanel') {
      setHidePanelName('')
      setHideHidden(true)
    } else {
      setMessageText('')
    }
    setFormKind(kind)
  }

  const parsedBalanceAmount = parseAmount(balanceAmount)
  const balanceValid = balanceDirection === 'zero' || parsedBalanceAmount > 0
  const parsedManualAmount = parseAmount(manualAmount)
  const manualValid = parsedManualAmount > 0 && manualReason.trim().length > 0
  const parsedLocationLimit = parseIntegerInput(locationLimitInput)
  const locationValid = parsedLocationLimit !== null
  const parsedTestLimit = parseIntegerInput(testLimitInput)
  const testLimitValid = parsedTestLimit !== null && parsedTestLimit <= 2147483647
  const hideValid = hidePanelName.trim().length > 0
  const messageValid = messageText.trim().length > 0 && [...messageText].length <= 4096

  const targetId = targetUserId ?? ''
  const blocked =
    (detail.data?.user_status ?? '').trim().toLowerCase() === 'block'

  const directionKey = (direction: AdminBalanceDirection) =>
    direction === 'add'
      ? 'admin.directionAdd'
      : direction === 'deduct'
        ? 'admin.directionDeduct'
        : 'admin.directionZero'

  return (
    <Sheet
      open={targetUserId !== null}
      onClose={onClose}
      title={t('admin.userTitle')}
      description={
        detail.data ? (
          <bdi dir="ltr" className="font-mono">
            {detail.data.username || detail.data.id}
          </bdi>
        ) : undefined
      }
    >
      {detail.isPending ? (
        <ListSkeleton rows={4} />
      ) : detail.isError || !detail.data ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(detail.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void detail.refetch()}
        />
      ) : (
        <>
          <div data-testid="admin-user-detail">
            <InfoRow label={t('service.username')}>
              <bdi dir="ltr" className="font-mono">
                {detail.data.username || '—'}
              </bdi>
            </InfoRow>
            <InfoRow label={t('account.id')}>
              <bdi dir="ltr" className="font-mono">
                {detail.data.id || '—'}
              </bdi>
            </InfoRow>
            <InfoRow label={t('common.balance')}>
              <Amount value={detail.data.balance ?? 0} />
            </InfoRow>
            <InfoRow label={t('account.phone')}>
              <bdi dir="ltr">{detail.data.phone || '—'}</bdi>
            </InfoRow>
            <InfoRow label={t('account.memberSince')}>
              {detail.data.register > 0 ? formatUnixDate(detail.data.register, lang) : '—'}
            </InfoRow>
            <InfoRow label={t('agent.role')}>{detail.data.agent || '—'}</InfoRow>
            <InfoRow label={t('service.status')}>
              <Badge variant={blocked ? 'destructive' : 'success'}>
                {detail.data.user_status || '—'}
              </Badge>
            </InfoRow>
            <InfoRow label={t('admin.affiliatesCount')}>
              {formatNumber(detail.data.affiliatescount ?? 0, lang)}
            </InfoRow>
            <InfoRow label={t('admin.locationLimit')}>
              {formatNumber(detail.data.limitchangeloc ?? 0, lang)}
            </InfoRow>
            <InfoRow label={t('admin.testAccountLimit')}>
              {formatNumber(detail.data.limit_usertest ?? 0, lang)}
            </InfoRow>
            <InfoRow label={t('admin.cardPaymentStatus')}>
              {detail.data.cardpayment ? t('admin.cardVisible') : t('admin.cardHidden')}
            </InfoRow>
            <InfoRow label={t('admin.hidePanel')}>
              {/* hide_panel is panel-scoped storage and always null on the
                  read side; never derive a boolean toggle from it. The
                  hide-panel form below collects panel_name + hidden. */}
              {detail.data.hide_panel ?? '—'}
            </InfoRow>
          </div>

          <p className="mt-4 mb-2 text-xs font-medium text-muted-foreground">
            {t('service.moreActions')}
          </p>
          <div className="grid grid-cols-2 gap-2">
            <Button
              variant="outline"
              size="sm"
              onClick={() => openForm('balanceAdjust')}
            >
              {t('admin.balanceAdjust')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => openForm('manualCredit')}
            >
              {t('admin.manualCredit')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'block',
                  serial: keys.beginAttempt('user-block'),
                  block: !blocked,
                })
              }}
            >
              {blocked ? t('admin.unblockUser') : t('admin.blockUser')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => openForm('locationLimit')}
            >
              {t('admin.locationLimit')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              data-testid="admin-user-test-limit"
              onClick={() => openForm('testLimit')}
            >
              {t('admin.testAccountLimit')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => openForm('hidePanel')}
            >
              {t('admin.hidePanel')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              data-testid="admin-user-card-visibility"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'cardVisibility',
                  serial: keys.beginAttempt('user-card-visibility'),
                  enabled: !detail.data.cardpayment,
                })
              }}
            >
              {detail.data.cardpayment ? t('admin.disableCardPayment') : t('admin.enableCardPayment')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'verify',
                  serial: keys.beginAttempt('user-verify'),
                  verified: true,
                })
              }}
            >
              {t('admin.verifyUser')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'verify',
                  serial: keys.beginAttempt('user-verify'),
                  verified: false,
                })
              }}
            >
              {t('admin.unverifyUser')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              data-testid="admin-user-channel-exempt"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'channelExempt',
                  serial: keys.beginAttempt('user-channel-exempt'),
                })
              }}
            >
              {t('admin.channelExempt')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'confirmPhone',
                  serial: keys.beginAttempt('user-confirm-phone'),
                })
              }}
            >
              {t('admin.confirmPhone')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'affiliatesRemove',
                  serial: keys.beginAttempt('user-affiliates-remove'),
                })
              }}
            >
              {t('admin.removeAffiliates')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => openForm('sendMessage')}
            >
              {t('admin.sendMessage')}
            </Button>
          </div>

          <p className="mt-5 mb-2 text-xs font-medium text-muted-foreground">
            {t('admin.balanceLog')}
          </p>
          {balanceLog.data && balanceLog.data.items.length > 0 ? (
            <ul className="space-y-2">
              {balanceLog.data.items.map((item, index) => (
                <li
                  key={`${item.time}-${index}`}
                  className="flex items-center justify-between gap-2 rounded-xl border border-border bg-background p-3 text-xs"
                >
                  <span className="min-w-0">
                    <span className="block truncate font-medium">
                      {item.source || '—'}
                      {item.reason ? ` · ${item.reason}` : ''}
                    </span>
                    <span className="block truncate text-[10px] text-muted-foreground">
                      {item.time || '—'}
                    </span>
                  </span>
                  <Amount value={item.amount} showUnit={false} className="shrink-0 font-bold" />
                </li>
              ))}
            </ul>
          ) : (
            <p className="rounded-xl border border-dashed border-border p-3 text-center text-[11px] text-muted-foreground">
              {t('admin.balanceLogEmpty')}
            </p>
          )}

          <p className="mt-5 mb-2 text-xs font-medium text-muted-foreground">
            {t('admin.userPayments')}
          </p>
          {payments.data && payments.data.items.length > 0 ? (
            <ul className="space-y-2">
              {payments.data.items.map((item) => (
                <li
                  key={item.id_order}
                  className="rounded-xl border border-border bg-background p-3 text-xs"
                >
                  <div className="flex items-center justify-between gap-2">
                    <bdi dir="ltr" className="min-w-0 truncate font-mono font-semibold">
                      {item.id_order || '—'}
                    </bdi>
                    <Amount value={item.price} className="shrink-0 font-bold" />
                  </div>
                  <p className="mt-1 truncate text-[11px] text-muted-foreground">
                    {item.method || '—'} · {formatGregorianDate(item.time, lang) || '—'}
                  </p>
                </li>
              ))}
            </ul>
          ) : (
            <p className="rounded-xl border border-dashed border-border p-3 text-center text-[11px] text-muted-foreground">
              {t('admin.paymentsEmpty')}
            </p>
          )}
        </>
      )}

      {detail.data ? (
        <AdminUserTransfer key={detail.data.id} fromUserId={detail.data.id} />
      ) : null}

      {formKind === 'balanceAdjust' ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.balanceAdjust')}
          footer={
            <Button
              className="w-full"
              disabled={!balanceValid}
              onClick={() =>
                setConfirm({
                  kind: 'balanceAdjust',
                  serial: formSerial,
                  direction: balanceDirection,
                  amount: parsedBalanceAmount,
                  reason: balanceReason.trim(),
                })
              }
            >
              {t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-balance-direction">{t('admin.balanceAdjust')}</Label>
              <select
                id="admin-balance-direction"
                className={SELECT_CLASS}
                value={balanceDirection}
                onChange={(event) =>
                  setBalanceDirection(event.target.value as AdminBalanceDirection)
                }
              >
                <option value="add">{t('admin.directionAdd')}</option>
                <option value="deduct">{t('admin.directionDeduct')}</option>
                <option value="zero">{t('admin.directionZero')}</option>
              </select>
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-balance-amount">{t('admin.amount')}</Label>
              <Input
                id="admin-balance-amount"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                disabled={balanceDirection === 'zero'}
                value={balanceAmount}
                onChange={(event) => setBalanceAmount(event.target.value)}
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-balance-reason">{t('admin.reasonOptional')}</Label>
              <Input
                id="admin-balance-reason"
                autoComplete="off"
                value={balanceReason}
                onChange={(event) => setBalanceReason(event.target.value)}
              />
            </div>
          </div>
        </Sheet>
      ) : null}

      {formKind === 'manualCredit' ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.manualCredit')}
          footer={
            <Button
              className="w-full"
              disabled={!manualValid}
              onClick={() =>
                setConfirm({
                  kind: 'manualCredit',
                  serial: formSerial,
                  amount: parsedManualAmount,
                  reason: manualReason.trim(),
                })
              }
            >
              {t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-manual-amount">{t('admin.amount')}</Label>
              <Input
                id="admin-manual-amount"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={manualAmount}
                onChange={(event) => setManualAmount(event.target.value)}
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-manual-reason">{t('admin.reason')}</Label>
              <Input
                id="admin-manual-reason"
                autoComplete="off"
                value={manualReason}
                onChange={(event) => setManualReason(event.target.value)}
              />
              {!manualReason.trim() ? (
                <p className="text-[11px] text-destructive">{t('admin.reasonRequired')}</p>
              ) : null}
            </div>
          </div>
        </Sheet>
      ) : null}

      {formKind === 'locationLimit' ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.locationLimit')}
          footer={
            <Button
              className="w-full"
              disabled={!locationValid || locationLimit.isPending}
              onClick={() => {
                const limit = parsedLocationLimit ?? 0
                locationLimit.mutate({
                  serial: formSerial,
                  targetUserId: targetId,
                  limit,
                  intent: JSON.stringify({ targetUserId: targetId, limit }),
                })
              }}
            >
              {locationLimit.isPending ? t('common.loading') : t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-1">
            <Label htmlFor="admin-location-limit">{t('admin.locationLimit')}</Label>
            <Input
              id="admin-location-limit"
              dir="ltr"
              inputMode="numeric"
              autoComplete="off"
              value={locationLimitInput}
              onChange={(event) => setLocationLimitInput(event.target.value)}
            />
          </div>
        </Sheet>
      ) : null}

      {formKind === 'testLimit' ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.testAccountLimit')}
          footer={
            <Button
              className="w-full"
              disabled={!testLimitValid || testLimit.isPending}
              onClick={() => {
                const limit = parsedTestLimit ?? 0
                testLimit.mutate({
                  serial: formSerial,
                  targetUserId: targetId,
                  limit,
                  intent: JSON.stringify({ targetUserId: targetId, limit }),
                })
              }}
            >
              {testLimit.isPending ? t('common.loading') : t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-1">
            <Label htmlFor="admin-user-test-limit-input">{t('admin.testAccountLimit')}</Label>
            <Input
              id="admin-user-test-limit-input"
              dir="ltr"
              inputMode="numeric"
              autoComplete="off"
              value={testLimitInput}
              onChange={(event) => setTestLimitInput(event.target.value)}
            />
          </div>
        </Sheet>
      ) : null}

      {formKind === 'hidePanel' ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.hidePanel')}
          footer={
            <Button
              className="w-full"
              disabled={!hideValid}
              onClick={() =>
                setConfirm({
                  kind: 'hidePanel',
                  serial: formSerial,
                  hidden: hideHidden,
                  panelName: hidePanelName.trim(),
                })
              }
            >
              {t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-hide-panel-name">{t('admin.panelName')}</Label>
              <Input
                id="admin-hide-panel-name"
                dir="ltr"
                autoComplete="off"
                value={hidePanelName}
                onChange={(event) => setHidePanelName(event.target.value)}
              />
              {!hideValid ? (
                <p className="text-[11px] text-destructive">{t('admin.panelNameRequired')}</p>
              ) : null}
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-hide-panel-hidden">{t('admin.hidePanel')}</Label>
              <select
                id="admin-hide-panel-hidden"
                className={SELECT_CLASS}
                value={hideHidden ? 'hide' : 'show'}
                onChange={(event) => setHideHidden(event.target.value === 'hide')}
              >
                <option value="hide">{t('admin.hideAction')}</option>
                <option value="show">{t('admin.showAction')}</option>
              </select>
            </div>
          </div>
        </Sheet>
      ) : null}

      {formKind === 'sendMessage' ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.sendMessage')}
          footer={
            <Button
              className="w-full"
              disabled={!messageValid || sendMessage.isPending}
              onClick={() =>
                sendMessage.mutate({
                  serial: formSerial,
                  targetUserId: targetId,
                  text: messageText,
                  intent: JSON.stringify({ targetUserId: targetId, text: messageText }),
                })
              }
            >
              {sendMessage.isPending ? t('common.loading') : t('admin.sendMessage')}
            </Button>
          }
        >
          <div className="space-y-1">
            <Label htmlFor="admin-send-message">{t('admin.messageText')}</Label>
            <Textarea
              id="admin-send-message"
              placeholder={t('admin.messagePlaceholder')}
              value={messageText}
              onChange={(event) => setMessageText(event.target.value)}
            />
          </div>
        </Sheet>
      ) : null}

      {confirm?.kind === 'balanceAdjust' ? (
        <ConfirmSheet
          title={t('admin.balanceAdjust')}
          description={t('admin.balanceAdjustDesc', {
            direction: t(directionKey(confirm.direction)),
            amount: formatToman(confirm.amount, lang),
          })}
          confirmLabel={t('common.confirm')}
          pending={balanceAdjust.isPending}
          destructive={confirm.direction !== 'add'}
          onConfirm={() =>
            balanceAdjust.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              direction: confirm.direction,
              amount: confirm.amount,
              reason: confirm.reason,
              intent: JSON.stringify({
                targetUserId: targetId,
                direction: confirm.direction,
                amount: confirm.amount,
                reason: confirm.reason,
              }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'manualCredit' ? (
        <ConfirmSheet
          title={t('admin.manualCredit')}
          description={t('admin.manualCreditDesc', {
            amount: formatToman(confirm.amount, lang),
          })}
          confirmLabel={t('common.confirm')}
          pending={manualCredit.isPending}
          onConfirm={() =>
            manualCredit.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              amount: confirm.amount,
              reason: confirm.reason,
              intent: JSON.stringify({
                targetUserId: targetId,
                amount: confirm.amount,
                reason: confirm.reason,
              }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'block' ? (
        <ConfirmSheet
          title={confirm.block ? t('admin.blockUser') : t('admin.unblockUser')}
          description={confirm.block ? t('admin.blockDesc') : t('admin.unblockDesc')}
          confirmLabel={t('common.confirm')}
          pending={blockUser.isPending}
          destructive={confirm.block}
          onConfirm={() =>
            blockUser.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              block: confirm.block,
              intent: JSON.stringify({ targetUserId: targetId, block: confirm.block }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'verify' ? (
        <ConfirmSheet
          title={confirm.verified ? t('admin.verifyUser') : t('admin.unverifyUser')}
          description={confirm.verified ? t('admin.verifyDesc') : t('admin.unverifyDesc')}
          confirmLabel={t('common.confirm')}
          pending={verifyUser.isPending}
          destructive={!confirm.verified}
          onConfirm={() =>
            verifyUser.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              verified: confirm.verified,
              intent: JSON.stringify({ targetUserId: targetId, verified: confirm.verified }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'confirmPhone' ? (
        <ConfirmSheet
          title={t('admin.confirmPhone')}
          description={t('admin.confirmPhoneDesc')}
          confirmLabel={t('common.confirm')}
          pending={confirmPhone.isPending}
          onConfirm={() =>
            confirmPhone.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              intent: JSON.stringify({ targetUserId: targetId }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'affiliatesRemove' ? (
        <ConfirmSheet
          title={t('admin.removeAffiliates')}
          description={t('admin.removeAffiliatesDesc')}
          confirmLabel={t('common.confirm')}
          pending={affiliatesRemove.isPending}
          destructive
          onConfirm={() =>
            affiliatesRemove.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              intent: JSON.stringify({ targetUserId: targetId }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'hidePanel' ? (
        <ConfirmSheet
          title={t('admin.hidePanel')}
          description={t('admin.hidePanelDesc', {
            action: t(confirm.hidden ? 'admin.hideAction' : 'admin.showAction'),
            panel: confirm.panelName,
          })}
          confirmLabel={t('common.confirm')}
          pending={hidePanel.isPending}
          destructive={confirm.hidden}
          onConfirm={() =>
            hidePanel.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              hidden: confirm.hidden,
              panelName: confirm.panelName,
              intent: JSON.stringify({
                targetUserId: targetId,
                hidden: confirm.hidden,
                panelName: confirm.panelName,
              }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'cardVisibility' ? (
        <ConfirmSheet
          title={confirm.enabled ? t('admin.enableCardPayment') : t('admin.disableCardPayment')}
          description={t('admin.cardVisibilityDesc', {
            action: t(confirm.enabled ? 'admin.enableCardPayment' : 'admin.disableCardPayment'),
          })}
          confirmLabel={t('common.confirm')}
          pending={cardVisibility.isPending}
          destructive={!confirm.enabled}
          onConfirm={() =>
            cardVisibility.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              enabled: confirm.enabled,
              intent: JSON.stringify({ targetUserId: targetId, enabled: confirm.enabled }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'channelExempt' ? (
        <ConfirmSheet
          title={t('admin.channelExempt')}
          description={t('admin.channelExemptDesc')}
          confirmLabel={t('common.confirm')}
          pending={channelExempt.isPending}
          onConfirm={() =>
            channelExempt.mutate({
              serial: confirm.serial,
              targetUserId: targetId,
              intent: JSON.stringify({ targetUserId: targetId }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

    </Sheet>
  )
}
