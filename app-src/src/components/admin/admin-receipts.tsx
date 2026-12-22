import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Wallet } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminReceiptConfirm,
  adminReceiptDelete,
  adminReceiptOverride,
  adminReceiptRefundHeld,
  adminReceiptReject,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { formatGregorianDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, formatToman, parseAmount } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { queryKeys, useAdminReceipts, useReceiptMedia } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminReceiptSummary, PaymentHistoryItem } from '../../lib/types'
import {
  paymentMethodKey,
  paymentStatusKey,
  paymentStatusVariant,
} from '../../lib/wallet'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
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

/** Receipt rows carry the payment fields; only the wallet extras differ. */
function asPayment(item: AdminReceiptSummary): PaymentHistoryItem {
  return {
    id_order: item.id_order,
    price: item.price,
    Payment_Method: item.method,
    payment_Status: item.status,
    time: item.time,
    reconciled: null,
    refunded_at: null,
  }
}

type FormKind = 'reject' | 'override'

type ConfirmState =
  | { kind: 'confirmReceipt'; serial: number; receipt: AdminReceiptSummary }
  | { kind: 'refundHeld'; serial: number; receipt: AdminReceiptSummary }
  | { kind: 'deleteReceipt'; serial: number; receipt: AdminReceiptSummary }
  | { kind: 'reject'; serial: number; receipt: AdminReceiptSummary; reason: string }
  | {
      kind: 'override'
      serial: number
      receipt: AdminReceiptSummary
      amount: number
      reason: string
    }

/**
 * Payments tab: pending (waiting) receipts with confirm / reject / override
 * sheets. Confirm is ConfirmSheet-gated; reject and override collect their
 * form first (override requires amount + reason) and then confirm. On
 * error the sheet stays open so the same attempt key can be retried.
 */
export function AdminReceipts() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [view, setView] = useState<'waiting' | 'held'>('waiting')
  const [page, setPage] = useState(1)
  const [formKind, setFormKind] = useState<FormKind | null>(null)
  const [selected, setSelected] = useState<AdminReceiptSummary | null>(null)
  const [formSerial, setFormSerial] = useState(0)
  const [rejectReason, setRejectReason] = useState('')
  const [overrideAmount, setOverrideAmount] = useState('')
  const [overrideReason, setOverrideReason] = useState('')
  const [confirm, setConfirm] = useState<ConfirmState | null>(null)
  const [mediaReceipt, setMediaReceipt] = useState<string | null>(null)

  const receipts = useAdminReceipts(true, page, PAGE_LIMIT, view === 'held' ? 'held' : '')
  const rows = receipts.data?.items ?? []
  const total = receipts.data?.total ?? rows.length
  const pages = receipts.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(apiErrorMessage(error, t))
  }

  const finishSuccess = (slot: string, serial: number, intent: string) => {
    keys.clearAttempt(slot, serial, intent)
    haptic.notification('success')
    toast.success(t('admin.operationDone'))
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
    void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
    setConfirm(null)
    setFormKind(null)
    setSelected(null)
  }

  const confirmReceipt = useMutation({
    mutationFn: (v: { serial: number; intent: string; receiptId: string }) =>
      adminReceiptConfirm(v.receiptId, keys.attemptKey('receipt-confirm', v.serial, v.intent)),
    onSuccess: (data, v) => {
      if (data?.delivered === true) {
        finishSuccess('receipt-confirm', v.serial, v.intent)
      } else {
        // Held/not-delivered: keep the sheet and its stored attempt key so
        // the same attempt can be retried, mirroring the 502-hold path.
        haptic.notification('error')
        toast.error(t('checkout.cardHeldDesc'))
      }
    },
    onError: showError,
  })

  const rejectReceipt = useMutation({
    mutationFn: (v: { serial: number; intent: string; receiptId: string; reason: string }) =>
      adminReceiptReject(v.receiptId, v.reason, keys.attemptKey('receipt-reject', v.serial, v.intent)),
    onSuccess: (_data, v) => finishSuccess('receipt-reject', v.serial, v.intent),
    onError: showError,
  })

  const overrideReceipt = useMutation({
    mutationFn: (v: {
      serial: number
      intent: string
      receiptId: string
      amount: number
      reason: string
    }) =>
      adminReceiptOverride(
        v.receiptId,
        v.amount,
        v.reason,
        keys.attemptKey('receipt-override', v.serial, v.intent),
      ),
    onSuccess: (_data, v) => finishSuccess('receipt-override', v.serial, v.intent),
    onError: showError,
  })

  const refundHeldReceipt = useMutation({
    mutationFn: (v: { serial: number; intent: string; receiptId: string }) =>
      adminReceiptRefundHeld(v.receiptId, keys.attemptKey('receipt-refund-held', v.serial, v.intent)),
    onSuccess: (_data, v) => finishSuccess('receipt-refund-held', v.serial, v.intent),
    onError: showError,
  })

  const deleteReceipt = useMutation({
    mutationFn: (v: { serial: number; intent: string; receiptId: string }) =>
      adminReceiptDelete(v.receiptId, keys.attemptKey('receipt-delete', v.serial, v.intent)),
    onSuccess: (_data, v) => finishSuccess('receipt-delete', v.serial, v.intent),
    onError: (error) => {
      if (error instanceof ApiError && error.message === 'settled') {
        haptic.notification('error')
        toast.error(t('admin.receiptSettled'))
        return
      }
      showError(error)
    },
  })

  const openForm = (kind: FormKind, receipt: AdminReceiptSummary) => {
    haptic.selection()
    setSelected(receipt)
    setFormSerial(keys.beginAttempt(kind === 'reject' ? 'receipt-reject' : 'receipt-override'))
    if (kind === 'reject') {
      setRejectReason('')
    } else {
      setOverrideAmount('')
      setOverrideReason('')
    }
    setFormKind(kind)
  }

  const parsedOverrideAmount = parseAmount(overrideAmount)
  const overrideValid = parsedOverrideAmount > 0 && overrideReason.trim().length > 0

  return (
    <div className="space-y-3" data-testid="admin-receipts">
      <div className="flex flex-wrap items-center gap-2">
        <Button
          variant={view === 'waiting' ? 'primary' : 'outline'}
          size="sm"
          onClick={() => {
            haptic.selection()
            setView('waiting')
            setPage(1)
            setConfirm(null)
            setFormKind(null)
            setSelected(null)
          }}
        >
          {t('admin.pendingReceiptsView')}
        </Button>
        <Button
          variant={view === 'held' ? 'primary' : 'outline'}
          size="sm"
          onClick={() => {
            haptic.selection()
            setView('held')
            setPage(1)
            setConfirm(null)
            setFormKind(null)
            setSelected(null)
          }}
        >
          {t('admin.heldReceipts')}
        </Button>
        <HelpMark label={t('help.filters.receipts.title')} title={t('help.filters.receipts.title')}>
          {t('help.filters.receipts.body')}
        </HelpMark>
      </div>
      {receipts.isPending ? (
        <ListSkeleton rows={4} />
      ) : receipts.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(receipts.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void receipts.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Wallet}
          title={t(view === 'held' ? 'admin.heldReceiptsEmpty' : 'admin.receiptsEmpty')}
          description={t(view === 'held' ? 'admin.heldReceiptsEmptyDesc' : 'admin.receiptsEmptyDesc')}
        />
      ) : (
        <>
          <p className="text-[11px] text-muted-foreground">
            {t('services.showingCount', {
              loaded: formatNumber(rows.length, lang),
              total: formatNumber(total, lang),
            })}
          </p>
          <ul className="space-y-2">
            {rows.map((item) => {
              const methodKey = paymentMethodKey(item.method)
              const payment = asPayment(item)
              return (
                <li
                  key={item.id_order}
                  className="rounded-2xl border border-border bg-card p-3 shadow-sm"
                >
                  <div className="flex items-center justify-between gap-2">
                    <bdi dir="ltr" className="min-w-0 truncate font-mono text-xs font-semibold">
                      {item.id_order || '—'}
                    </bdi>
                    <Badge variant={paymentStatusVariant(payment)} className="shrink-0">
                      {t(paymentStatusKey(payment))}
                    </Badge>
                  </div>
                  <div className="mt-1 flex items-center justify-between gap-2">
                    <Amount value={item.price} className="text-sm font-bold" />
                    <span className="min-w-0 truncate text-[11px] text-muted-foreground">
                      {methodKey ? t(methodKey) : item.method || '—'}
                      {' · '}
                      {formatGregorianDate(item.time, lang) || '—'}
                    </span>
                  </div>
                  {item.duplicate_of ? (
                    <p className="mt-1 text-[11px] text-destructive">
                      {t('admin.receiptDuplicateHint', { id: item.duplicate_of, type: item.match_type ?? '—' })}
                    </p>
                  ) : null}
                  {item.ocr_preview ? (
                    <p dir="auto" className="mt-1 line-clamp-2 text-[11px] text-muted-foreground">{item.ocr_preview}</p>
                  ) : null}
                  <div className="mt-2 flex flex-wrap gap-2">
                    {item.has_media || item.receipt_type === 'text' ? (
                      <Button
                        variant="outline"
                        size="sm"
                        data-testid={`receipt-media-open-${item.id_order}`}
                        onClick={() => {
                          haptic.selection()
                          setMediaReceipt(item.id_order)
                        }}
                      >
                        {t('admin.viewReceipt')}
                      </Button>
                    ) : null}
                    {view === 'held' ? (
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => {
                          haptic.selection()
                          setConfirm({
                            kind: 'refundHeld',
                            serial: keys.beginAttempt('receipt-refund-held'),
                            receipt: item,
                          })
                        }}
                      >
                        {t('admin.refundHeldReceipt')}
                      </Button>
                    ) : (
                      <>
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => {
                            haptic.selection()
                            setConfirm({
                              kind: 'confirmReceipt',
                              serial: keys.beginAttempt('receipt-confirm'),
                              receipt: item,
                            })
                          }}
                        >
                          {t('admin.confirmReceipt')}
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => openForm('reject', item)}
                        >
                          {t('admin.rejectReceipt')}
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => openForm('override', item)}
                        >
                          {t('admin.overrideReceipt')}
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
                          data-testid="admin-receipt-delete"
                          onClick={() => {
                            haptic.selection()
                            setConfirm({
                              kind: 'deleteReceipt',
                              serial: keys.beginAttempt('receipt-delete'),
                              receipt: item,
                            })
                          }}
                        >
                          {t('admin.receiptDelete')}
                        </Button>
                      </>
                    )}
                  </div>
                </li>
              )
            })}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || receipts.isFetching}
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
              disabled={pages === 0 || page >= pages || receipts.isFetching}
              onClick={() => {
                haptic.selection()
                if (pages > 0) setPage((value) => Math.min(pages, value + 1))
              }}
            >
              {t('common.next')}
              <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
            </Button>
          </div>
          <ReceiptMediaSheet receiptId={mediaReceipt} onClose={() => setMediaReceipt(null)} />
        </>
      )}

      {formKind === 'reject' && selected ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.rejectReceipt')}
          description={
            <bdi dir="ltr" className="font-mono">
              {selected.id_order}
            </bdi>
          }
          footer={
            <Button
              className="w-full"
              onClick={() =>
                setConfirm({
                  kind: 'reject',
                  serial: formSerial,
                  receipt: selected,
                  reason: rejectReason.trim(),
                })
              }
            >
              {t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-1">
            <Label htmlFor="admin-receipt-reject-reason">{t('admin.reasonOptional')}</Label>
            <Input
              id="admin-receipt-reject-reason"
              autoComplete="off"
              value={rejectReason}
              onChange={(event) => setRejectReason(event.target.value)}
            />
          </div>
        </Sheet>
      ) : null}

      {formKind === 'override' && selected ? (
        <Sheet
          open
          onClose={() => setFormKind(null)}
          title={t('admin.overrideReceipt')}
          description={
            <bdi dir="ltr" className="font-mono">
              {selected.id_order}
            </bdi>
          }
          footer={
            <Button
              className="w-full"
              disabled={!overrideValid}
              onClick={() =>
                setConfirm({
                  kind: 'override',
                  serial: formSerial,
                  receipt: selected,
                  amount: parsedOverrideAmount,
                  reason: overrideReason.trim(),
                })
              }
            >
              {t('common.confirm')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <div className="flex items-center gap-1">
                <Label htmlFor="admin-receipt-override-amount">{t('admin.amount')}</Label>
                <HelpMark
                  label={t('help.destructive.receiptOverride.title')}
                  title={t('help.destructive.receiptOverride.title')}
                >
                  {t('help.destructive.receiptOverride.body')}
                </HelpMark>
              </div>
              <Input
                id="admin-receipt-override-amount"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={overrideAmount}
                onChange={(event) => setOverrideAmount(event.target.value)}
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-receipt-override-reason">{t('admin.reason')}</Label>
              <Input
                id="admin-receipt-override-reason"
                autoComplete="off"
                value={overrideReason}
                onChange={(event) => setOverrideReason(event.target.value)}
              />
              {!overrideReason.trim() ? (
                <p className="text-[11px] text-destructive">{t('admin.reasonRequired')}</p>
              ) : null}
            </div>
          </div>
        </Sheet>
      ) : null}

      {confirm?.kind === 'confirmReceipt' ? (
        <ConfirmSheet
          title={t('admin.confirmReceipt')}
          description={t('admin.confirmReceiptDesc', {
            amount: formatToman(confirm.receipt.price ?? 0, lang),
          })}
          confirmLabel={t('common.confirm')}
          pending={confirmReceipt.isPending}
          onConfirm={() =>
            confirmReceipt.mutate({
              serial: confirm.serial,
              receiptId: confirm.receipt.id_order,
              intent: JSON.stringify({ receiptId: confirm.receipt.id_order }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'refundHeld' ? (
        <ConfirmSheet
          title={t('admin.refundHeldReceipt')}
          description={t('admin.refundHeldReceiptDesc', {
            amount: formatToman(confirm.receipt.price ?? 0, lang),
          })}
          confirmLabel={t('common.confirm')}
          pending={refundHeldReceipt.isPending}
          destructive
          onConfirm={() =>
            refundHeldReceipt.mutate({
              serial: confirm.serial,
              receiptId: confirm.receipt.id_order,
              intent: JSON.stringify({ receiptId: confirm.receipt.id_order }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'reject' ? (
        <ConfirmSheet
          title={t('admin.rejectReceipt')}
          description={t('admin.rejectReceiptDesc')}
          confirmLabel={t('common.confirm')}
          pending={rejectReceipt.isPending}
          destructive
          onConfirm={() =>
            rejectReceipt.mutate({
              serial: confirm.serial,
              receiptId: confirm.receipt.id_order,
              reason: confirm.reason,
              intent: JSON.stringify({
                receiptId: confirm.receipt.id_order,
                reason: confirm.reason,
              }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'override' ? (
        <ConfirmSheet
          title={t('admin.overrideReceipt')}
          description={t('admin.overrideReceiptDesc', {
            amount: formatToman(confirm.amount, lang),
          })}
          confirmLabel={t('common.confirm')}
          pending={overrideReceipt.isPending}
          onConfirm={() =>
            overrideReceipt.mutate({
              serial: confirm.serial,
              receiptId: confirm.receipt.id_order,
              amount: confirm.amount,
              reason: confirm.reason,
              intent: JSON.stringify({
                receiptId: confirm.receipt.id_order,
                amount: confirm.amount,
                reason: confirm.reason,
              }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}

      {confirm?.kind === 'deleteReceipt' ? (
        <ConfirmSheet
          title={t('admin.receiptDeleteTitle')}
          description={t('admin.receiptDeleteDesc', { id: confirm.receipt.id_order })}
          confirmLabel={t('admin.receiptDelete')}
          pending={deleteReceipt.isPending}
          destructive
          onConfirm={() =>
            deleteReceipt.mutate({
              serial: confirm.serial,
              receiptId: confirm.receipt.id_order,
              intent: JSON.stringify({ receiptId: confirm.receipt.id_order }),
            })
          }
          onClose={() => setConfirm(null)}
        />
      ) : null}
    </div>
  )
}

function ReceiptMediaSheet({ receiptId, onClose }: { receiptId: string | null; onClose: () => void }) {
  const { t } = useI18n()
  const media = useReceiptMedia(receiptId !== null, receiptId ?? '')
  const [url, setUrl] = useState('')
  useEffect(() => {
    if (!media.data) {
      setUrl('')
      return
    }
    const objectUrl = URL.createObjectURL(media.data)
    setUrl(objectUrl)
    return () => URL.revokeObjectURL(objectUrl)
  }, [media.data])
  return (
    <Sheet open={receiptId !== null} onClose={onClose} title={t('admin.receiptImageTitle')}>
      {media.isPending ? (
        <ListSkeleton rows={3} />
      ) : media.isError || !url ? (
        <p className="text-sm text-muted-foreground">{t('admin.receiptImageUnavailable')}</p>
      ) : (
        <img data-testid="receipt-media-image" src={url} alt={t('admin.receiptImageTitle')} className="w-full rounded-xl" />
      )}
    </Sheet>
  )
}
