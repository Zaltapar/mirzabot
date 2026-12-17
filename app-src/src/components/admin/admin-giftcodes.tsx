import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Gift, Plus, Search, Trash2 } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { toast } from 'sonner'

import { adminGiftCodeCreate, adminGiftCodeDelete } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminGiftCodeDetail, useAdminGiftCodes } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminGiftCode } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Amount } from '../ui/amount'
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
const SLOT_DELETE = 'giftcode-delete'
const CODE_PATTERN = /^[A-Za-z0-9]{1,64}$/

interface GiftCodeForm {
  code: string
  price: string
  limit_use: string
}

interface GiftCodeDeleteConfirm {
  giftcode: AdminGiftCode
  serial: number
}

function giftCodeErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError && error.message === 'code_exists') {
    return t('admin.codeExists')
  }
  return apiErrorMessage(error, t)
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
 * Catalog gift codes section: searchable/paged list, create sheet (code,
 * price, limit_use with inline `code_exists` error), read-only detail sheet
 * and keyed destructive delete ConfirmSheet.
 */
export function AdminGiftCodes() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(1)
  const [createOpen, setCreateOpen] = useState(false)
  const [form, setForm] = useState<GiftCodeForm>({ code: '', price: '', limit_use: '' })
  const [formError, setFormError] = useState('')
  const [selected, setSelected] = useState<AdminGiftCode | null>(null)
  const [deleteConfirm, setDeleteConfirm] = useState<GiftCodeDeleteConfirm | null>(null)

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  useEffect(() => {
    setPage(1)
  }, [search])

  const giftCodes = useAdminGiftCodes(true, {
    q: search,
    page,
    limit: PAGE_LIMIT,
  })
  const rows = giftCodes.data?.items ?? []
  const total = giftCodes.data?.total ?? rows.length
  const pages = giftCodes.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  const detail = useAdminGiftCodeDetail(selected !== null, selected?.id ?? 0)

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(giftCodeErrorText(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const createGiftCode = useMutation({
    mutationFn: (v: { code: string; price: number; limitUse: number }) =>
      adminGiftCodeCreate(v.code, v.price, v.limitUse),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setCreateOpen(false)
      setForm({ code: '', price: '', limit_use: '' })
      setFormError('')
    },
    onError: (error) => {
      const message = giftCodeErrorText(error, t)
      setFormError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const deleteGiftCode = useMutation({
    mutationFn: (v: { id: number; serial: number; intent: string }) =>
      adminGiftCodeDelete(v.id, keys.attemptKey(SLOT_DELETE, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_DELETE, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
      setSelected(null)
    },
    onError: showError,
  })

  const openCreate = () => {
    haptic.selection()
    setFormError('')
    setForm({ code: '', price: '', limit_use: '' })
    setCreateOpen(true)
  }

  const openDelete = (item: AdminGiftCode) => {
    haptic.selection()
    setDeleteConfirm({
      giftcode: item,
      serial: keys.beginAttempt(SLOT_DELETE),
    })
  }

  const trimmedCode = form.code.trim()
  const parsedPrice = form.price.trim() === '' ? null : parseIntegerInput(form.price)
  const parsedLimit = form.limit_use.trim() === '' ? null : parseIntegerInput(form.limit_use)
  const formValid =
    CODE_PATTERN.test(trimmedCode) && parsedPrice !== null && parsedLimit !== null

  const submitCreate = () => {
    if (!formValid || parsedPrice === null || parsedLimit === null) return
    setFormError('')
    createGiftCode.mutate({
      code: trimmedCode,
      price: parsedPrice,
      limitUse: parsedLimit,
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-giftcodes">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Gift className="size-4 text-brand" aria-hidden />
          {t('admin.giftCodesTitle')}
        </h2>
        <Button size="sm" data-testid="admin-giftcodes-create" onClick={openCreate}>
          <Plus className="size-4" aria-hidden />
          {t('admin.createGiftCode')}
        </Button>
      </div>

      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <Input
          id="admin-giftcode-search"
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('admin.searchGiftCodes')}
          aria-label={t('common.search')}
          className="h-11 pe-3 ps-9"
        />
      </div>

      {giftCodes.isPending ? (
        <ListSkeleton rows={4} />
      ) : giftCodes.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(giftCodes.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void giftCodes.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Gift}
          title={t('admin.giftCodesEmpty')}
          description={t('admin.giftCodesEmptyDesc')}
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
            {rows.map((item) => (
              <li key={item.id} data-testid="admin-giftcode-row">
                <button
                  type="button"
                  onClick={() => {
                    haptic.selection()
                    setSelected(item)
                  }}
                  className="flex w-full items-center gap-3 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                >
                  <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-tint text-brand">
                    <Gift className="size-4" aria-hidden />
                  </span>
                  <span className="min-w-0 flex-1">
                    <bdi dir="ltr" className="block truncate font-mono text-sm font-semibold">
                      {item.code || '—'}
                    </bdi>
                    <span className="mt-0.5 block text-[11px] text-muted-foreground">
                      {t('admin.limitUse')}: {formatNumber(item.limit_use, lang)} ·{' '}
                      {t('admin.usedCount')}: {formatNumber(item.limit_used, lang)}
                    </span>
                  </span>
                  <span className="shrink-0">
                    <Amount value={item.price} showUnit={false} className="text-sm font-bold" />
                  </span>
                  <ChevronRight
                    className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
                    aria-hidden
                  />
                </button>
              </li>
            ))}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || giftCodes.isFetching}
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
              disabled={pages === 0 || page >= pages || giftCodes.isFetching}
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

      {createOpen ? (
        <Sheet
          open
          onClose={() => {
            setCreateOpen(false)
            setFormError('')
          }}
          title={t('admin.createGiftCode')}
          footer={
            <Button
              className="w-full"
              disabled={!formValid || createGiftCode.isPending}
              onClick={submitCreate}
            >
              {createGiftCode.isPending ? t('common.loading') : t('common.save')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-giftcode-code">{t('admin.code')}</Label>
              <Input
                id="admin-giftcode-code"
                dir="ltr"
                autoComplete="off"
                value={form.code}
                onChange={(event) =>
                  setForm((current) => ({ ...current, code: event.target.value }))
                }
              />
              {form.code.trim() === '' ? (
                <p className="text-[11px] text-destructive">{t('admin.codeRequired')}</p>
              ) : !CODE_PATTERN.test(trimmedCode) ? (
                <p className="text-[11px] text-destructive">{t('admin.codeInvalid')}</p>
              ) : null}
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-giftcode-price">{t('admin.price')}</Label>
                <Input
                  id="admin-giftcode-price"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.price}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, price: event.target.value }))
                  }
                />
                {parsedPrice === null ? (
                  <p className="text-[11px] text-destructive">{t('admin.priceInvalid')}</p>
                ) : null}
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-giftcode-limit">{t('admin.limitUse')}</Label>
                <Input
                  id="admin-giftcode-limit"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.limit_use}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, limit_use: event.target.value }))
                  }
                />
                {parsedLimit === null ? (
                  <p className="text-[11px] text-destructive">{t('admin.limitInvalid')}</p>
                ) : null}
              </div>
            </div>
            {formError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {formError}
              </p>
            ) : null}
          </div>
        </Sheet>
      ) : null}

      {selected ? (
        <Sheet
          open
          onClose={() => setSelected(null)}
          title={t('admin.giftCodeDetail')}
          description={
            <bdi dir="ltr" className="font-mono">
              {selected.code}
            </bdi>
          }
        >
          {detail.isError ? (
            <ErrorState
              title={t('errors.title')}
              message={apiErrorMessage(detail.error, t)}
              retryLabel={t('common.retry')}
              onRetry={() => void detail.refetch()}
            />
          ) : detail.isPending || !detail.data ? (
            <ListSkeleton rows={4} />
          ) : (
            <div data-testid="admin-giftcode-detail">
              <InfoRow label={t('admin.code')}>
                <bdi dir="ltr" className="font-mono">
                  {detail.data.code || '—'}
                </bdi>
              </InfoRow>
              <InfoRow label={t('admin.price')}>
                <Amount value={detail.data.price} />
              </InfoRow>
              <InfoRow label={t('admin.limitUse')}>
                {formatNumber(detail.data.limit_use, lang)}
              </InfoRow>
              <InfoRow label={t('admin.usedCount')}>
                <Badge variant={detail.data.limit_used > 0 ? 'warning' : 'muted'}>
                  {formatNumber(detail.data.limit_used, lang)}
                </Badge>
              </InfoRow>
              <Button
                variant="outline"
                size="sm"
                className="mt-4 w-full text-destructive"
                onClick={() => openDelete(detail.data)}
              >
                <Trash2 className="size-3.5" aria-hidden />
                {t('admin.deleteGiftCode')}
              </Button>
            </div>
          )}
        </Sheet>
      ) : null}

      {deleteConfirm ? (
        <ConfirmSheet
          title={t('admin.deleteGiftCode')}
          description={t('admin.deleteGiftCodeDesc', { code: deleteConfirm.giftcode.code })}
          confirmLabel={t('common.delete')}
          pending={deleteGiftCode.isPending}
          destructive
          onConfirm={() =>
            deleteGiftCode.mutate({
              id: deleteConfirm.giftcode.id,
              serial: deleteConfirm.serial,
              intent: JSON.stringify({ giftcodeId: deleteConfirm.giftcode.id }),
            })
          }
          onClose={() => setDeleteConfirm(null)}
        />
      ) : null}
    </section>
  )
}
