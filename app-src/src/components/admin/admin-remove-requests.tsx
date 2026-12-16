import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Trash2 } from 'lucide-react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminRemoveRequestDecide,
  type AdminRemoveRequestDecideOptions,
} from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, formatToman, parseIntegerInput } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys, useAdminRemoveRequests } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminRemoveRequestSummary } from '../../lib/types'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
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

const PAGE_LIMIT = 10
const SLOT = 'remove-request-decide'

interface DecideConfirm {
  request: AdminRemoveRequestSummary
  serial: number
  decision: 'approve' | 'reject'
  refund: boolean
  amount: number | undefined
  reason: string
}

/**
 * Remove-requests sub-section of the Orders tab: waiting cancel_service
 * rows with an approve/reject sheet. The decide sheet mirrors ConfirmSheet
 * copy and shows the refund amount when an approve refunds (manual amount
 * when given, otherwise the server-computed credit wording).
 */
export function AdminRemoveRequestsSection() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<AdminRemoveRequestSummary | null>(null)
  const [decideSerial, setDecideSerial] = useState(0)
  const [decision, setDecision] = useState<'approve' | 'reject'>('approve')
  const [refund, setRefund] = useState(false)
  const [amountInput, setAmountInput] = useState('')
  const [reasonInput, setReasonInput] = useState('')
  const [confirm, setConfirm] = useState<DecideConfirm | null>(null)

  const requests = useAdminRemoveRequests(true, page, PAGE_LIMIT)
  const rows = requests.data?.items ?? []
  const pages = requests.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(apiErrorMessage(error, t))
  }

  const decide = useMutation({
    mutationFn: (v: {
      serial: number
      intent: string
      idInvoice: string
      decision: 'approve' | 'reject'
      options: AdminRemoveRequestDecideOptions
    }) =>
      adminRemoveRequestDecide(v.idInvoice, v.decision, v.options, keys.attemptKey(SLOT, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      setConfirm(null)
      setSelected(null)
    },
    onError: showError,
  })

  const openDecide = (request: AdminRemoveRequestSummary) => {
    haptic.selection()
    setDecideSerial(keys.beginAttempt(SLOT))
    setDecision('approve')
    setRefund(false)
    setAmountInput('')
    setReasonInput('')
    setSelected(request)
  }

  // Strict integer parse (not parseAmount): non-numeric text must block
  // submit instead of silently becoming a 0-Toman manual refund. Validity
  // is scoped to when the manual amount is actually used (approve +
  // refund, like the balance-adjust zero precedent): typed garbage left
  // in the state must not trap the sheet after switching to Reject or
  // unchecking refund, where the amount is irrelevant.
  const trimmedAmount = amountInput.trim()
  const parsedManualAmount = trimmedAmount ? parseIntegerInput(amountInput) : undefined
  const manualAmount = parsedManualAmount ?? undefined
  const amountValid =
    !(decision === 'approve' && refund) ||
    trimmedAmount === '' ||
    (parsedManualAmount !== null && parsedManualAmount !== undefined && parsedManualAmount >= 0)

  const openConfirm = () => {
    if (!selected || !amountValid) return
    setConfirm({
      request: selected,
      serial: decideSerial,
      decision,
      refund: decision === 'approve' && refund,
      amount: decision === 'approve' && refund ? manualAmount : undefined,
      reason: reasonInput.trim(),
    })
  }

  const confirmDescription = (state: DecideConfirm): string => {
    if (state.decision === 'reject') {
      return state.reason
        ? `${t('admin.decideDescReject')} ${state.reason}`
        : t('admin.decideDescReject')
    }
    if (state.refund && state.amount !== undefined) {
      return t('admin.decideDescApproveRefund', {
        amount: formatToman(state.amount, lang),
      })
    }
    if (state.refund) {
      return t('admin.decideDescApproveRefundGeneric')
    }
    return t('admin.decideDescApprove')
  }

  return (
    <section className="space-y-3" data-testid="admin-remove-requests">
      <h3 className="flex items-center gap-2 text-sm font-semibold">
        <Trash2 className="size-4 text-brand" aria-hidden />
        {t('admin.removeRequests')}
      </h3>

      {requests.isPending ? (
        <ListSkeleton rows={3} />
      ) : requests.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(requests.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void requests.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Trash2}
          title={t('admin.removeRequestsEmpty')}
          description={t('admin.removeRequestsEmptyDesc')}
        />
      ) : (
        <>
          <ul className="space-y-2">
            {rows.map((item) => (
              <li
                key={item.id_invoice}
                className="rounded-2xl border border-border bg-card p-3 shadow-sm"
              >
                <div className="flex items-center justify-between gap-2">
                  <bdi dir="ltr" className="min-w-0 truncate font-mono text-sm font-semibold">
                    {item.username || item.id_invoice}
                  </bdi>
                  <Badge className="shrink-0">{item.status || '—'}</Badge>
                </div>
                {item.description ? (
                  <p className="mt-1 text-[11px] leading-5 text-muted-foreground">
                    {item.description}
                  </p>
                ) : null}
                <div className="mt-2 flex items-center justify-between gap-2">
                  <span className="min-w-0 truncate text-[10px] text-muted-foreground">
                    <bdi dir="ltr" className="font-mono">
                      {item.id_invoice}
                    </bdi>
                    {' · '}
                    {item.time ?? '—'}
                  </span>
                  <Button variant="outline" size="sm" onClick={() => openDecide(item)}>
                    {t('admin.decide')}
                  </Button>
                </div>
              </li>
            ))}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || requests.isFetching}
              onClick={() => {
                haptic.selection()
                setPage((value) => Math.max(1, value - 1))
              }}
            >
              <ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />
              {t('common.prev')}
            </Button>
            <span className="text-[11px] text-muted-foreground">
              {t('common.pageOf', {
                page: formatNumber(page, lang),
                total: formatNumber(totalPages, lang),
              })}
            </span>
            <Button
              variant="outline"
              size="sm"
              disabled={pages === 0 || page >= pages || requests.isFetching}
              onClick={() => {
                haptic.selection()
                if (pages > 0) setPage((value) => Math.min(pages, value + 1))
              }}
            >
              {t('common.next')}
              <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
            </Button>
          </div>
        </>
      )}

      {selected ? (
        <Sheet
          open
          onClose={() => setSelected(null)}
          title={t('admin.decide')}
          description={
            <bdi dir="ltr" className="font-mono">
              {selected.username || selected.id_invoice}
            </bdi>
          }
          footer={
            <Button
              className="w-full"
              disabled={!amountValid}
              onClick={openConfirm}
            >
              {t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-decide-decision">{t('admin.decide')}</Label>
              <select
                id="admin-decide-decision"
                className="min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                value={decision}
                onChange={(event) => setDecision(event.target.value as 'approve' | 'reject')}
              >
                <option value="approve">{t('admin.decideApprove')}</option>
                <option value="reject">{t('admin.decideReject')}</option>
              </select>
            </div>

            {decision === 'approve' ? (
              <>
                <label className="flex min-h-11 items-center gap-2 text-sm">
                  <input
                    id="admin-decide-refund"
                    type="checkbox"
                    className="size-4 accent-primary"
                    checked={refund}
                    onChange={(event) => setRefund(event.target.checked)}
                  />
                  {t('admin.refundWithCredit')}
                </label>
                <div className="space-y-1">
                  <Label htmlFor="admin-decide-amount">
                    {t('admin.manualRefundAmount')}
                  </Label>
                  <Input
                    id="admin-decide-amount"
                    dir="ltr"
                    inputMode="numeric"
                    autoComplete="off"
                    disabled={!refund}
                    value={amountInput}
                    onChange={(event) => setAmountInput(event.target.value)}
                  />
                </div>
              </>
            ) : (
              <div className="space-y-1">
                <Label htmlFor="admin-decide-reason">{t('admin.reasonOptional')}</Label>
                <Input
                  id="admin-decide-reason"
                  autoComplete="off"
                  value={reasonInput}
                  onChange={(event) => setReasonInput(event.target.value)}
                />
              </div>
            )}
          </div>
        </Sheet>
      ) : null}

      {confirm ? (
        <ConfirmSheet
          title={t('admin.decide')}
          description={confirmDescription(confirm)}
          confirmLabel={t('common.confirm')}
          pending={decide.isPending}
          destructive={confirm.decision === 'reject' || (confirm.decision === 'approve')}
          onConfirm={() => {
            const options: AdminRemoveRequestDecideOptions =
              confirm.decision === 'reject'
                ? { reason: confirm.reason }
                : {
                    refund: confirm.refund,
                    ...(confirm.amount !== undefined ? { amount: confirm.amount } : {}),
                  }
            decide.mutate({
              serial: confirm.serial,
              idInvoice: confirm.request.id_invoice,
              decision: confirm.decision,
              options,
              intent: JSON.stringify({
                idInvoice: confirm.request.id_invoice,
                decision: confirm.decision,
                options,
              }),
            })
          }}
          onClose={() => setConfirm(null)}
        />
      ) : null}
    </section>
  )
}
