import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import { adminUserTransfer, type AdminUserTransferPayload } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, formatToman } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys, useAdminUserTransferPreview } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminUserTransferAccount } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { ErrorState } from '../ui/state'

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

const SLOT = 'user-transfer'

/** Stable server blocker codes mapped to their translated line. */
const BLOCKER_KEYS: Record<string, TranslationKey> = {
  same_user: 'admin.transferBlockerSameUser',
  source_agent: 'admin.transferBlockerSourceAgent',
  source_referrals: 'admin.transferBlockerSourceReferrals',
  admin_account: 'admin.transferBlockerAdminAccount',
  source_busy: 'admin.transferBlockerSourceBusy',
  target_busy: 'admin.transferBlockerTargetBusy',
  botsaz_conflict: 'admin.transferBlockerBotsazConflict',
  reagent_conflict: 'admin.transferBlockerReagentConflict',
  target_id_too_long: 'admin.transferBlockerTargetIdTooLong',
  target_id_exceeds_bigint: 'admin.transferBlockerTargetIdExceedsBigint',
  balance_overflow: 'admin.transferBlockerBalanceOverflow',
  source_reserved: 'admin.transferBlockerSourceReserved',
}

/** Stable server warning codes mapped to their translated line. */
const WARNING_KEYS: Record<string, TranslationKey> = {
  source_balance_nonzero: 'admin.transferWarningSourceBalance',
  source_blocked: 'admin.transferWarningSourceBlocked',
  target_blocked: 'admin.transferWarningTargetBlocked',
  profile_discarded: 'admin.transferWarningProfileDiscarded',
  shared_panel_username: 'admin.transferWarningSharedPanelUsername',
  botsaz_moved: 'admin.transferWarningBotsazMoved',
}

/** The frozen reference-table keys mapped to human labels. */
const TABLE_KEYS: Record<string, TranslationKey> = {
  payment_report: 'admin.transferTablePaymentReport',
  invoice: 'admin.transferTableInvoice',
  support_message: 'admin.transferTableSupportMessage',
  service_other: 'admin.transferTableServiceOther',
  giftcode_consumed: 'admin.transferTableGiftcodeConsumed',
  cancel_service: 'admin.transferTableCancelService',
  import_request: 'admin.transferTableImportRequest',
  wheel_list: 'admin.transferTableWheelList',
  balance_log: 'admin.transferTableBalanceLog',
  botsaz: 'admin.transferTableBotsaz',
  message_rule_sent: 'admin.transferTableMessageRuleSent',
  user_action_stats: 'admin.transferTableUserActionStats',
  reagent_report: 'admin.transferTableReagentReport',
}

interface TransferAttempt {
  serial: number
  intent: string
  payload: AdminUserTransferPayload
}

/** Compact identity + balance summary of one side of the transfer. */
function AccountCard({
  label,
  account,
}: {
  label: string
  account: AdminUserTransferAccount
}) {
  const { t, lang } = useI18n()
  return (
    <div className="space-y-0.5 rounded-lg border border-border bg-background p-2">
      <p className="font-semibold text-foreground">{label}</p>
      <p className="flex flex-wrap items-center gap-1">
        <bdi dir="ltr" className="font-mono">
          {account.username || '—'}
        </bdi>
        <span>·</span>
        <bdi dir="ltr" className="font-mono">
          {account.id}
        </bdi>
      </p>
      <p>
        {t('admin.transferBalance')}: <Amount value={account.balance} />
      </p>
      <p>
        {t('admin.transferAgent')}: {account.agent || '—'}
      </p>
      <p>
        {t('admin.transferStatus')}: {account.user_status || '—'}
      </p>
      <p>
        {t('admin.transferActiveServices')}:{' '}
        {formatNumber(account.active_invoices, lang)}
      </p>
    </div>
  )
}

/**
 * Account-transfer section of the admin user sheet: preview the merge of the
 * source user into a typed target id, show every blocker/warning and moved
 * row count, then require the admin to type the source id back before the
 * destructive ConfirmSheet. The write always carries the preview's plan
 * token and one persistent per-attempt idempotency key, so a retry can never
 * merge twice.
 */
export function AdminUserTransfer({ fromUserId }: { fromUserId: string }) {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()

  const [toUserId, setToUserId] = useState('')
  const [confirmId, setConfirmId] = useState('')
  const [confirm, setConfirm] = useState<TransferAttempt | null>(null)
  const [confirmError, setConfirmError] = useState('')

  const preview = useAdminUserTransferPreview(/^[1-9]\d{0,99}$/.test(toUserId), fromUserId, toUserId)
  const canSubmit = preview.data?.can_transfer === true && confirmId.trim() === fromUserId

  const mutation = useMutation({
    mutationFn: (attempt: TransferAttempt) =>
      adminUserTransfer(
        attempt.payload,
        keys.attemptKey(SLOT, attempt.serial, attempt.intent),
      ),
    onSuccess: (_data, attempt) => {
      keys.clearAttempt(SLOT, attempt.serial, attempt.intent)
      haptic.notification('success')
      toast.success(t('admin.transferDone'))
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      setConfirm(null)
      setConfirmError('')
      setToUserId('')
      setConfirmId('')
    },
    onError: (error, attempt) => {
      haptic.notification('error')
      if (
        error instanceof ApiError &&
        (error.message === 'state_changed' || error.message === 'transfer_blocked')
      ) {
        keys.clearAttempt(SLOT, attempt.serial, attempt.intent)
        setConfirm(null)
        setConfirmError('')
        toast.error(t('admin.transferStateChanged'))
        void preview.refetch()
        return
      }
      const message =
        error instanceof ApiError && error.message === 'invalid'
          ? t('admin.transferConfirmMismatch')
          : apiErrorMessage(error, t)
      setConfirmError(message)
      toast.error(message)
    },
  })

  const openConfirm = () => {
    if (!preview.data || preview.data.can_transfer !== true) return
    if (confirmId.trim() !== fromUserId) return
    haptic.selection()
    setConfirmError('')
    const payload: AdminUserTransferPayload = {
      from_user_id: fromUserId,
      to_user_id: toUserId,
      confirm_user_id: confirmId.trim(),
      expected_plan: preview.data.plan,
    }
    const attempt: TransferAttempt = {
      serial: keys.beginAttempt(SLOT),
      intent: JSON.stringify(payload),
      payload,
    }
    setConfirm(attempt)
    mutation.mutate(attempt)
  }

  return (
    <section
      className="mt-4 space-y-3 rounded-2xl border border-destructive/30 bg-card p-3 shadow-sm"
      data-testid="admin-user-transfer"
    >
      <div>
        <h2 className="text-sm font-semibold">{t('admin.transferTitle')}</h2>
        <p className="text-[11px] text-muted-foreground">{t('admin.transferDesc')}</p>
      </div>

      <div className="space-y-1">
        <Label htmlFor="admin-user-transfer-to">{t('admin.transferTarget')}</Label>
        <Input
          id="admin-user-transfer-to"
          data-testid="admin-user-transfer-to"
          dir="ltr"
          inputMode="numeric"
          autoComplete="off"
          value={toUserId}
          onChange={(event) => {
            setConfirmError('')
            setToUserId(event.target.value)
          }}
        />
        <p className="text-[10px] text-muted-foreground">{t('admin.transferTargetHint')}</p>
      </div>

      {preview.isPending ? (
        <p className="text-[11px] text-muted-foreground">{t('common.loading')}</p>
      ) : null}

      {preview.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(preview.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void preview.refetch()}
        />
      ) : null}

      {preview.data ? (
        <div
          data-testid="admin-user-transfer-preview"
          className="space-y-2 rounded-xl bg-muted/40 p-3 text-[11px] text-muted-foreground"
        >
          <p className="text-xs font-medium text-foreground">{t('admin.transferPreview')}</p>
          <AccountCard label={t('admin.transferFrom')} account={preview.data.from} />
          <AccountCard label={t('admin.transferTo')} account={preview.data.to} />

          {preview.data.from.balance > 0 ? (
            <p className="rounded-lg bg-warning/10 p-2 text-warning-foreground">
              {t('admin.transferBalanceAdded', {
                amount: formatToman(preview.data.from.balance, lang),
              })}
            </p>
          ) : null}

          <div className="space-y-0.5">
            <p className="font-medium text-foreground">{t('admin.transferMoves')}</p>
            {Object.entries(preview.data.counts).map(([tableKey, count]) =>
              count.from === 0 && count.to === 0 ? null : (
                <div key={tableKey} className="flex items-center justify-between gap-2">
                  <span>{TABLE_KEYS[tableKey] ? t(TABLE_KEYS[tableKey]) : tableKey}</span>
                  <span dir="ltr" className="font-mono tabular-nums">
                    {formatNumber(count.from, lang)} → {formatNumber(count.to, lang)}
                  </span>
                </div>
              ),
            )}
          </div>

          <div data-testid="admin-user-transfer-blockers" className="space-y-0.5">
            {preview.data.blockers.length > 0 ? (
              <>
                <p className="font-medium text-foreground">{t('admin.transferBlockers')}</p>
                {preview.data.blockers.map((code) => (
                  <p key={code} className="text-destructive">
                    {BLOCKER_KEYS[code] ? t(BLOCKER_KEYS[code]) : code}
                  </p>
                ))}
              </>
            ) : preview.data.can_transfer ? (
              <p className="text-success-foreground">{t('admin.transferReady')}</p>
            ) : null}
            {preview.data.warnings.length > 0 ? (
              <>
                <p className="mt-1 font-medium text-foreground">{t('admin.transferWarnings')}</p>
                {preview.data.warnings.map((code) => (
                  <p key={code} className="text-warning-foreground">
                    {WARNING_KEYS[code] ? t(WARNING_KEYS[code]) : code}
                  </p>
                ))}
              </>
            ) : null}
          </div>
        </div>
      ) : null}

      {preview.data ? (
        <div className="space-y-3">
          <div className="space-y-1">
            <Label htmlFor="admin-user-transfer-confirm">
              {t('admin.transferConfirmId', { id: fromUserId })}
            </Label>
            <Input
              id="admin-user-transfer-confirm"
              data-testid="admin-user-transfer-confirm"
              dir="ltr"
              inputMode="numeric"
              autoComplete="off"
              value={confirmId}
              onChange={(event) => {
                setConfirmError('')
                setConfirmId(event.target.value)
              }}
            />
            {confirmId.trim() !== '' && confirmId.trim() !== fromUserId ? (
              <p className="text-[11px] text-destructive">
                {t('admin.transferConfirmMismatch')}
              </p>
            ) : null}
          </div>

          <Button
            variant="destructive"
            className="w-full"
            data-testid="admin-user-transfer-submit"
            disabled={!canSubmit || mutation.isPending}
            onClick={openConfirm}
          >
            {mutation.isPending ? t('common.loading') : t('admin.transferSubmit')}
          </Button>
        </div>
      ) : null}

      {confirm ? (
        <ConfirmSheet
          title={t('admin.transferConfirmTitle', {
            from: String(confirm.payload.from_user_id),
            to: String(confirm.payload.to_user_id),
          })}
          description={
            confirmError ||
            t('admin.transferConfirmBody', {
              from: String(confirm.payload.from_user_id),
              to: String(confirm.payload.to_user_id),
            })
          }
          confirmLabel={t('admin.transferConfirm')}
          pending={mutation.isPending}
          destructive
          onClose={() => {
            if (mutation.isPending) return
            keys.clearAttempt(SLOT, confirm.serial, confirm.intent)
            setConfirm(null)
            setConfirmError('')
          }}
          onConfirm={() => mutation.mutate(confirm)}
        />
      ) : null}
    </section>
  )
}
