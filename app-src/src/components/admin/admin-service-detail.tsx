import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useRef, useState, type ReactNode } from 'react'
import { toast } from 'sonner'

import {
  adminServiceDisable,
  adminServiceExtend,
  adminServiceHardDelete,
  adminServiceRemove,
  adminServiceRemoveRefund,
} from '../../lib/admin-actions'
import { formatHistoryDate, formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatToman, parseIntegerInput } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys, useAdminServiceDetail } from '../../lib/queries'
import { statusLabelKey } from '../../lib/status'
import { haptic } from '../../lib/telegram'
import type { AdminServiceAutoExtend } from '../../lib/types'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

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

/**
 * Read-only auto-renew state of the service. Display only: this section has
 * no mutation controls (admin mutations are out of scope in this phase).
 */
function AutoRenewSection({ state }: { state: AdminServiceAutoExtend }) {
  const { t, lang } = useI18n()
  return (
    <>
      <p className="mt-4 mb-2 text-xs font-medium text-muted-foreground">
        {t('admin.autoRenewTitle')}
      </p>
      <InfoRow label={t('admin.autoRenewSpec')}>
        <Badge variant={state.enabled ? 'success' : 'muted'}>
          {state.enabled ? t('admin.autoRenewEnabled') : t('admin.autoRenewDisabled')}
        </Badge>
      </InfoRow>
      <InfoRow label={t('admin.autoRenewVolume')}>
        <bdi dir="ltr">{state.spec.volume_gb ?? '—'}</bdi>
      </InfoRow>
      <InfoRow label={t('admin.autoRenewDays')}>
        <bdi dir="ltr">{state.spec.days ?? '—'}</bdi>
      </InfoRow>
      <InfoRow label={t('admin.autoRenewProduct')}>
        {state.spec.product_name || state.spec.product_id || '—'}
      </InfoRow>
      <InfoRow label={t('admin.autoRenewPrice')}>
        {state.spec.price !== null ? <Amount value={state.spec.price} /> : '—'}
      </InfoRow>
      <InfoRow label={t('admin.autoRenewPricePolicy')}>
        {state.spec.renew_at_any_price
          ? t('admin.autoRenewAnyPrice')
          : t('admin.autoRenewCurrentPriceOnly')}
      </InfoRow>
      <InfoRow label={t('admin.autoRenewRetries')}>
        <bdi dir="ltr">{state.retries}</bdi>
      </InfoRow>
      <InfoRow label={t('admin.autoRenewAttempts')}>
        <bdi dir="ltr">{state.attempts}</bdi>
      </InfoRow>
      <InfoRow label={t('admin.autoRenewLastAttempt')}>
        {formatUnixDate(state.last_attempt_at, lang) || '—'}
      </InfoRow>
    </>
  )
}

type ConfirmState =
  | { kind: 'disable'; serial: number; disabled: boolean }
  | { kind: 'remove'; serial: number }
  | { kind: 'removeRefund'; serial: number }
  | { kind: 'hardDelete'; serial: number }

/**
 * Admin service detail sheet: invoice fields plus extend / disable /
 * remove / remove+refund / hard-delete. Every destructive op sits behind a
 * destructive ConfirmSheet (the refund sheet shows the amount); on error
 * the sheet stays open so the same attempt key can be retried.
 */
export function AdminServiceDetailSheet({
  idInvoice,
  onClose,
}: {
  idInvoice: string | null
  onClose: () => void
}) {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const enabled = idInvoice !== null && idInvoice.length > 0
  const detail = useAdminServiceDetail(enabled, idInvoice ?? '')

  const [confirm, setConfirm] = useState<ConfirmState | null>(null)
  const [extendOpen, setExtendOpen] = useState(false)
  const [extendSerial, setExtendSerial] = useState(0)
  const [extendVolume, setExtendVolume] = useState('')
  const [extendDays, setExtendDays] = useState('')

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(apiErrorMessage(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
    void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
  }

  const finishSuccess = (slot: string, serial: number, intent: string, closeDetail: boolean) => {
    keys.clearAttempt(slot, serial, intent)
    haptic.notification('success')
    toast.success(t('admin.operationDone'))
    invalidateAdmin()
    setConfirm(null)
    setExtendOpen(false)
    if (closeDetail) onClose()
  }

  const extend = useMutation({
    mutationFn: (v: {
      serial: number
      intent: string
      idInvoice: string
      volumeGb: number
      days: number
    }) =>
      adminServiceExtend(
        v.idInvoice,
        v.volumeGb,
        v.days,
        keys.attemptKey('service-extend', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('service-extend', v.serial, v.intent, false),
    onError: showError,
  })

  const disable = useMutation({
    mutationFn: (v: {
      serial: number
      intent: string
      idInvoice: string
      disabled: boolean
    }) =>
      adminServiceDisable(
        v.idInvoice,
        v.disabled,
        keys.attemptKey('service-disable', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('service-disable', v.serial, v.intent, false),
    onError: showError,
  })

  const remove = useMutation({
    mutationFn: (v: { serial: number; intent: string; idInvoice: string }) =>
      adminServiceRemove(
        v.idInvoice,
        keys.attemptKey('service-remove', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('service-remove', v.serial, v.intent, true),
    onError: showError,
  })

  const removeRefund = useMutation({
    mutationFn: (v: { serial: number; intent: string; idInvoice: string }) =>
      adminServiceRemoveRefund(
        v.idInvoice,
        keys.attemptKey('service-remove-refund', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('service-remove-refund', v.serial, v.intent, true),
    onError: showError,
  })

  const hardDelete = useMutation({
    mutationFn: (v: { serial: number; intent: string; idInvoice: string }) =>
      adminServiceHardDelete(
        v.idInvoice,
        keys.attemptKey('service-hard-delete', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('service-hard-delete', v.serial, v.intent, true),
    onError: showError,
  })

  const invoiceId = idInvoice ?? ''
  // Either-field contract: an empty field counts as 0 (the backend accepts
  // volume_gb/days each >= 0 and rejects only both-zero), while non-empty
  // garbage text stays invalid via the strict parser.
  const parsedVolume =
    extendVolume.trim() === '' ? 0 : parseIntegerInput(extendVolume)
  const parsedDays = extendDays.trim() === '' ? 0 : parseIntegerInput(extendDays)
  const extendValid =
    parsedVolume !== null &&
    parsedDays !== null &&
    (parsedVolume > 0 || parsedDays > 0)

  const openExtend = () => {
    haptic.selection()
    setExtendSerial(keys.beginAttempt('service-extend'))
    setExtendVolume('')
    setExtendDays('')
    setExtendOpen(true)
  }

  const statusKey = statusLabelKey(detail.data?.status ?? '')
  const statusText =
    statusKey === 'status.unknown' ? detail.data?.status || '—' : t(statusKey)
  const normalizedStatus = (detail.data?.status ?? '').trim().toLowerCase()
  const isDisabled = normalizedStatus === 'disablebyadmin' || normalizedStatus === 'disabled'

  return (
    <Sheet
      open={idInvoice !== null}
      onClose={onClose}
      title={t('admin.serviceTitle')}
      description={
        detail.data ? (
          <bdi dir="ltr" className="font-mono">
            {detail.data.username || detail.data.id_invoice}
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
        <div data-testid="admin-service-detail">
          <InfoRow label={t('service.username')}>
            <bdi dir="ltr" className="font-mono">
              {detail.data.username || '—'}
            </bdi>
          </InfoRow>
          <InfoRow label={t('account.id')}>
            <bdi dir="ltr" className="font-mono">
              {detail.data.id_invoice || '—'}
            </bdi>
          </InfoRow>
          <InfoRow label={t('admin.location')}>{detail.data.location || '—'}</InfoRow>
          <InfoRow label={t('service.product')}>{detail.data.product || '—'}</InfoRow>
          <InfoRow label={t('checkout.price')}>
            <Amount value={detail.data.price ?? 0} />
          </InfoRow>
          <InfoRow label={t('admin.soldAt')}>
            {formatHistoryDate(detail.data.time_sell, lang) || '—'}
          </InfoRow>
          <InfoRow label={t('service.status')}>
            <Badge variant={isDisabled ? 'muted' : 'default'}>{statusText}</Badge>
          </InfoRow>
          <InfoRow label={t('agent.volume')}>
            <bdi dir="ltr">{detail.data.volume || '—'}</bdi>
          </InfoRow>
          <InfoRow label={t('agent.time')}>
            <bdi dir="ltr">{detail.data.service_time || '—'}</bdi>
          </InfoRow>
          <InfoRow label={t('service.note')}>{detail.data.note || '—'}</InfoRow>

          <AutoRenewSection state={detail.data.auto_extend} />

          <p className="mt-4 mb-2 text-xs font-medium text-muted-foreground">
            {t('service.moreActions')}
          </p>
          <div className="grid grid-cols-2 gap-2">
            <Button variant="outline" size="sm" onClick={openExtend}>
              {t('admin.serviceExtend')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'disable',
                  serial: keys.beginAttempt('service-disable'),
                  disabled: !isDisabled,
                })
              }}
            >
              {isDisabled ? t('admin.enableService') : t('admin.disableService')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'remove',
                  serial: keys.beginAttempt('service-remove'),
                })
              }}
            >
              {t('admin.removeService')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                haptic.selection()
                setConfirm({
                  kind: 'removeRefund',
                  serial: keys.beginAttempt('service-remove-refund'),
                })
              }}
            >
              {t('admin.removeRefund')}
            </Button>
            <div className="col-span-2 flex items-center gap-2">
              <Button
                variant="outline"
                size="sm"
                className="flex-1 text-destructive"
                onClick={() => {
                  haptic.selection()
                  setConfirm({
                    kind: 'hardDelete',
                    serial: keys.beginAttempt('service-hard-delete'),
                  })
                }}
              >
                {t('admin.hardDelete')}
              </Button>
              <HelpMark
                label={t('help.destructive.serviceHardDelete.title')}
                title={t('help.destructive.serviceHardDelete.title')}
              >
                {t('help.destructive.serviceHardDelete.body')}
              </HelpMark>
            </div>
          </div>
        </div>
      )}

      {extendOpen ? (
        <Sheet
          open
          onClose={() => setExtendOpen(false)}
          title={t('admin.serviceExtend')}
          footer={
            <Button
              className="w-full"
              disabled={!extendValid || extend.isPending}
              onClick={() => {
                const volumeGb = parsedVolume ?? 0
                const days = parsedDays ?? 0
                extend.mutate({
                  serial: extendSerial,
                  idInvoice: invoiceId,
                  volumeGb,
                  days,
                  intent: JSON.stringify({ idInvoice: invoiceId, volumeGb, days }),
                })
              }}
            >
              {extend.isPending ? t('common.loading') : t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-extend-volume">{t('plans.trafficGb')}</Label>
              <Input
                id="admin-extend-volume"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={extendVolume}
                onChange={(event) => setExtendVolume(event.target.value)}
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-extend-days">{t('admin.days')}</Label>
              <Input
                id="admin-extend-days"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={extendDays}
                onChange={(event) => setExtendDays(event.target.value)}
              />
            </div>
            {!extendValid ? (
              <p className="text-[11px] text-destructive">{t('admin.extendInvalid')}</p>
            ) : null}
          </div>
        </Sheet>
      ) : null}

      {confirm?.kind === 'disable' ? (
        <ConfirmSheet
          title={confirm.disabled ? t('admin.disableService') : t('admin.enableService')}
          description={confirm.disabled ? t('admin.disableDesc') : t('admin.enableDesc')}
          confirmLabel={t('common.confirm')}
          pending={disable.isPending}
          destructive={confirm.disabled}
          onConfirm={() =>
            disable.mutate({
              serial: confirm.serial,
              idInvoice: invoiceId,
              disabled: confirm.disabled,
              intent: JSON.stringify({ idInvoice: invoiceId, disabled: confirm.disabled }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'remove' ? (
        <ConfirmSheet
          title={t('admin.removeService')}
          description={t('admin.removeDesc')}
          confirmLabel={t('common.confirm')}
          pending={remove.isPending}
          destructive
          onConfirm={() =>
            remove.mutate({
              serial: confirm.serial,
              idInvoice: invoiceId,
              intent: JSON.stringify({ idInvoice: invoiceId }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'removeRefund' && detail.data ? (
        <ConfirmSheet
          title={t('admin.removeRefund')}
          description={t('admin.removeRefundDesc', {
            amount: formatToman(detail.data.price ?? 0, lang),
          })}
          confirmLabel={t('common.confirm')}
          pending={removeRefund.isPending}
          destructive
          onConfirm={() =>
            removeRefund.mutate({
              serial: confirm.serial,
              idInvoice: invoiceId,
              intent: JSON.stringify({ idInvoice: invoiceId }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'hardDelete' ? (
        <ConfirmSheet
          title={t('admin.hardDelete')}
          description={t('admin.hardDeleteDesc')}
          confirmLabel={t('common.confirm')}
          pending={hardDelete.isPending}
          destructive
          onConfirm={() =>
            hardDelete.mutate({
              serial: confirm.serial,
              idInvoice: invoiceId,
              intent: JSON.stringify({ idInvoice: invoiceId }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

    </Sheet>
  )
}
