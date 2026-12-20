import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Plus, Search, Tag, Trash2 } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { toast } from 'sonner'

import {
  adminDiscountCreate,
  adminDiscountDelete,
  adminDiscountUpdate,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminDiscountDetail, useAdminDiscounts } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminDiscount } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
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
const SLOT_DELETE = 'discount-delete'
const CODE_PATTERN = /^[A-Za-z0-9]{1,64}$/

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

interface DiscountForm {
  code: string
  percent: string
  limit_use: string
  agent: string
  use_first: string
  use_user: string
  product_code: string
  panel_code: string
  hours: string
  type: string
}

interface DiscountDeleteConfirm {
  discount: AdminDiscount
  serial: number
}

function emptyDiscountForm(): DiscountForm {
  return {
    code: '',
    percent: '',
    limit_use: '',
    agent: 'allusers',
    use_first: '0',
    use_user: '',
    product_code: '',
    panel_code: '',
    hours: '',
    type: 'all',
  }
}

function discountErrorText(error: unknown, t: TFunction): string {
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
 * Catalog discount codes section: searchable/paged list, create sheet with
 * all contract fields (`code_exists` inline), detail sheet with hours /
 * limit_use update and keyed destructive delete ConfirmSheet.
 */
export function AdminDiscounts() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(1)
  const [createOpen, setCreateOpen] = useState(false)
  const [form, setForm] = useState<DiscountForm>(emptyDiscountForm)
  const [formError, setFormError] = useState('')
  const [selected, setSelected] = useState<AdminDiscount | null>(null)
  const [updateHours, setUpdateHours] = useState('')
  const [updateLimit, setUpdateLimit] = useState('')
  const [updateError, setUpdateError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<DiscountDeleteConfirm | null>(null)

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  useEffect(() => {
    setPage(1)
  }, [search])

  const discounts = useAdminDiscounts(true, {
    q: search,
    page,
    limit: PAGE_LIMIT,
  })
  const rows = discounts.data?.items ?? []
  const total = discounts.data?.total ?? rows.length
  const pages = discounts.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  const detail = useAdminDiscountDetail(selected !== null, selected?.id ?? 0)

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(discountErrorText(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const createDiscount = useMutation({
    mutationFn: (v: {
      code: string
      percent: number
      limitUse: number
      agent?: string
      useFirst: string
      useUser?: number
      productCode?: string
      panelCode?: string
      hours?: number
      type: string
    }) =>
      adminDiscountCreate({
        code: v.code,
        percent: v.percent,
        limit_use: v.limitUse,
        agent: v.agent,
        use_first: v.useFirst,
        use_user: v.useUser,
        product_code: v.productCode,
        panel_code: v.panelCode,
        hours: v.hours,
        type: v.type,
      }),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setCreateOpen(false)
      setForm(emptyDiscountForm())
      setFormError('')
    },
    onError: (error) => {
      const message = discountErrorText(error, t)
      setFormError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const updateDiscount = useMutation({
    mutationFn: (v: { id: number; hours?: number; limitUse?: number }) =>
      adminDiscountUpdate(v.id, { hours: v.hours, limit_use: v.limitUse }),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setUpdateError('')
      setUpdateHours('')
    },
    onError: (error) => {
      const message = discountErrorText(error, t)
      setUpdateError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const deleteDiscount = useMutation({
    mutationFn: (v: { id: number; serial: number; intent: string }) =>
      adminDiscountDelete(v.id, keys.attemptKey(SLOT_DELETE, v.serial, v.intent)),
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
    setForm(emptyDiscountForm())
    setFormError('')
    setCreateOpen(true)
  }

  const openDetail = (item: AdminDiscount) => {
    haptic.selection()
    setSelected(item)
    setUpdateHours('')
    setUpdateLimit(String(item.limit))
    setUpdateError('')
  }

  const openDelete = (item: AdminDiscount) => {
    haptic.selection()
    setDeleteConfirm({
      discount: item,
      serial: keys.beginAttempt(SLOT_DELETE),
    })
  }

  const trimmedCode = form.code.trim()
  const parsedPercent = form.percent.trim() === '' ? null : parseIntegerInput(form.percent)
  const parsedLimit = form.limit_use.trim() === '' ? null : parseIntegerInput(form.limit_use)
  const parsedUseUser = form.use_user.trim() === '' ? undefined : parseIntegerInput(form.use_user)
  const parsedHours = form.hours.trim() === '' ? undefined : parseIntegerInput(form.hours)
  const useUserExceedsLimit =
    parsedUseUser !== undefined &&
    parsedUseUser !== null &&
    parsedLimit !== null &&
    parsedLimit > 0 &&
    parsedUseUser > parsedLimit
  const formValid =
    CODE_PATTERN.test(trimmedCode) &&
    parsedPercent !== null &&
    parsedPercent >= 1 &&
    parsedPercent <= 100 &&
    parsedLimit !== null &&
    parsedUseUser !== null &&
    parsedHours !== null &&
    !useUserExceedsLimit

  const submitCreate = () => {
    if (
      !formValid ||
      parsedPercent === null ||
      parsedLimit === null ||
      parsedUseUser === null ||
      parsedHours === null
    ) {
      return
    }
    setFormError('')
    createDiscount.mutate({
      code: trimmedCode,
      percent: parsedPercent,
      limitUse: parsedLimit,
      agent: form.agent || undefined,
      useFirst: form.use_first,
      useUser: parsedUseUser,
      productCode: form.product_code.trim() || undefined,
      panelCode: form.panel_code.trim() || undefined,
      hours: parsedHours,
      type: form.type,
    })
  }

  const parsedUpdateHours = updateHours.trim() === '' ? undefined : parseIntegerInput(updateHours)
  const parsedUpdateLimit = updateLimit.trim() === '' ? undefined : parseIntegerInput(updateLimit)
  const updateValid =
    parsedUpdateHours !== null &&
    parsedUpdateLimit !== null &&
    (parsedUpdateHours !== undefined || parsedUpdateLimit !== undefined)

  const submitUpdate = () => {
    if (!selected || !updateValid || parsedUpdateHours === null || parsedUpdateLimit === null) {
      return
    }
    setUpdateError('')
    updateDiscount.mutate({
      id: selected.id,
      hours: parsedUpdateHours,
      limitUse: parsedUpdateLimit,
    })
  }

  const typeLabel = (value: string): string => {
    if (value === 'buy') return t('admin.typeBuy')
    if (value === 'extend') return t('admin.typeExtend')
    if (value === 'all') return t('admin.typeAll')
    return value || '—'
  }

  const shown = detail.data ?? selected

  return (
    <section className="space-y-3" data-testid="admin-discounts">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Tag className="size-4 text-brand" aria-hidden />
          {t('admin.discountsTitle')}
        </h2>
        <Button size="sm" data-testid="admin-discounts-create" onClick={openCreate}>
          <Plus className="size-4" aria-hidden />
          {t('admin.createDiscount')}
        </Button>
      </div>

      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <Input
          id="admin-discount-search"
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('admin.searchDiscounts')}
          aria-label={t('common.search')}
          className="h-11 pe-3 ps-9"
        />
      </div>

      {discounts.isPending ? (
        <ListSkeleton rows={4} />
      ) : discounts.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(discounts.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void discounts.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Tag}
          title={t('admin.discountsEmpty')}
          description={t('admin.discountsEmptyDesc')}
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
              <li key={item.id} data-testid="admin-discount-row">
                <button
                  type="button"
                  onClick={() => openDetail(item)}
                  className="flex w-full items-center gap-3 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                >
                  <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-tint text-brand">
                    <Tag className="size-4" aria-hidden />
                  </span>
                  <span className="min-w-0 flex-1">
                    <bdi dir="ltr" className="block truncate font-mono text-sm font-semibold">
                      {item.code || '—'}
                    </bdi>
                    <span className="mt-0.5 block truncate text-[11px] text-muted-foreground">
                      {formatNumber(item.percent, lang)}% · {t('admin.limitUse')}:{' '}
                      {formatNumber(item.limit, lang)} · {t('admin.usedCount')}:{' '}
                      {formatNumber(item.used, lang)}
                    </span>
                  </span>
                  <Badge variant="muted">{typeLabel(item.type)}</Badge>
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
              disabled={page <= 1 || discounts.isFetching}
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
              disabled={pages === 0 || page >= pages || discounts.isFetching}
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
          title={t('admin.createDiscount')}
          footer={
            <Button
              className="w-full"
              disabled={!formValid || createDiscount.isPending}
              onClick={submitCreate}
            >
              {createDiscount.isPending ? t('common.loading') : t('common.save')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-discount-code">{t('admin.code')}</Label>
                <Input
                  id="admin-discount-code"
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
              <div className="space-y-1">
                <Label htmlFor="admin-discount-percent">{t('admin.percent')}</Label>
                <Input
                  id="admin-discount-percent"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.percent}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, percent: event.target.value }))
                  }
                />
                {parsedPercent === null ||
                parsedPercent < 1 ||
                parsedPercent > 100 ? (
                  <p className="text-[11px] text-destructive">{t('admin.percentInvalid')}</p>
                ) : null}
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-discount-limit">{t('admin.limitUse')}</Label>
                <Input
                  id="admin-discount-limit"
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
              <div className="space-y-1">
                <Label htmlFor="admin-discount-agent">{t('admin.agent')}</Label>
                <select
                  id="admin-discount-agent"
                  className={SELECT_CLASS}
                  value={form.agent}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, agent: event.target.value }))
                  }
                >
                  <option value="allusers">{t('admin.depositRole.allusers')}</option>
                  <option value="f">{t('admin.depositRole.f')}</option>
                  <option value="n">{t('admin.depositRole.n')}</option>
                  <option value="n2">{t('admin.depositRole.n2')}</option>
                </select>
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-discount-use-first">{t('admin.useFirst')}</Label>
                <select
                  id="admin-discount-use-first"
                  className={SELECT_CLASS}
                  value={form.use_first}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, use_first: event.target.value }))
                  }
                >
                  <option value="0">{t('admin.no')}</option>
                  <option value="1">{t('admin.yes')}</option>
                </select>
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-discount-use-user">{t('admin.useUser')}</Label>
                <Input
                  id="admin-discount-use-user"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.use_user}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, use_user: event.target.value }))
                  }
                />
                {useUserExceedsLimit ? (
                  <p className="text-[11px] text-destructive">{t('admin.invalidNumber')}</p>
                ) : null}
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-discount-product">{t('admin.productCode')}</Label>
                <Input
                  id="admin-discount-product"
                  dir="ltr"
                  autoComplete="off"
                  placeholder={t('admin.typeAll')}
                  value={form.product_code}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, product_code: event.target.value }))
                  }
                />
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-discount-panel">{t('admin.panelCode')}</Label>
                <Input
                  id="admin-discount-panel"
                  dir="ltr"
                  autoComplete="off"
                  placeholder="/all"
                  value={form.panel_code}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, panel_code: event.target.value }))
                  }
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-discount-hours">{t('admin.hours')}</Label>
                <Input
                  id="admin-discount-hours"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.hours}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, hours: event.target.value }))
                  }
                />
                {parsedHours === null ? (
                  <p className="text-[11px] text-destructive">{t('admin.invalidNumber')}</p>
                ) : null}
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-discount-type">{t('admin.discountType')}</Label>
                <select
                  id="admin-discount-type"
                  className={SELECT_CLASS}
                  value={form.type}
                  onChange={(event) =>
                    setForm((current) => ({ ...current, type: event.target.value }))
                  }
                >
                  <option value="all">{t('admin.typeAll')}</option>
                  <option value="buy">{t('admin.typeBuy')}</option>
                  <option value="extend">{t('admin.typeExtend')}</option>
                </select>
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

      {selected && shown ? (
        <Sheet
          open
          onClose={() => setSelected(null)}
          title={t('admin.discountDetail')}
          description={
            <bdi dir="ltr" className="font-mono">
              {shown.code}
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
          ) : detail.isPending ? (
            <ListSkeleton rows={4} />
          ) : (
            <div data-testid="admin-discount-detail">
              <InfoRow label={t('admin.code')}>
                <bdi dir="ltr" className="font-mono">
                  {shown.code || '—'}
                </bdi>
              </InfoRow>
              <InfoRow label={t('admin.percent')}>
                {formatNumber(shown.percent, lang)}%
              </InfoRow>
              <InfoRow label={t('admin.limitUse')}>{formatNumber(shown.limit, lang)}</InfoRow>
              <InfoRow label={t('admin.usedCount')}>
                <Badge variant={shown.used > 0 ? 'warning' : 'muted'}>
                  {formatNumber(shown.used, lang)}
                </Badge>
              </InfoRow>
              <InfoRow label={t('admin.agent')}>{shown.agent || '—'}</InfoRow>
              <InfoRow label={t('admin.useFirst')}>
                {shown.use_first === '1' ? t('admin.yes') : t('admin.no')}
              </InfoRow>
              <InfoRow label={t('admin.useUser')}>{shown.use_user || '—'}</InfoRow>
              <InfoRow label={t('admin.productCode')}>
                <bdi dir="ltr" className="font-mono">
                  {shown.product_name || shown.product_code || '—'}
                </bdi>
              </InfoRow>
              <InfoRow label={t('admin.panelCode')}>
                <bdi dir="ltr" className="font-mono">
                  {shown.panel_name || shown.panel_code || '—'}
                </bdi>
              </InfoRow>
              <InfoRow label={t('admin.ticketTime')}>
                {Number(shown.time) > 0 ? formatUnixDate(Number(shown.time), lang) : '—'}
              </InfoRow>
              <InfoRow label={t('admin.discountType')}>{typeLabel(shown.type)}</InfoRow>

              <div className="mt-4 space-y-2 rounded-xl border border-border p-3">
                <p className="text-xs font-medium">{t('admin.updateDiscount')}</p>
                <p className="text-[11px] text-muted-foreground">
                  {t('admin.updateDiscountDesc')}
                </p>
                <div className="grid grid-cols-2 gap-2">
                  <div className="space-y-1">
                    <Label htmlFor="admin-discount-update-hours">{t('admin.hours')}</Label>
                    <Input
                      id="admin-discount-update-hours"
                      dir="ltr"
                      inputMode="numeric"
                      autoComplete="off"
                      value={updateHours}
                      onChange={(event) => setUpdateHours(event.target.value)}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label htmlFor="admin-discount-update-limit">{t('admin.limitUse')}</Label>
                    <Input
                      id="admin-discount-update-limit"
                      dir="ltr"
                      inputMode="numeric"
                      autoComplete="off"
                      value={updateLimit}
                      onChange={(event) => setUpdateLimit(event.target.value)}
                    />
                  </div>
                </div>
                {parsedUpdateHours === null || parsedUpdateLimit === null ? (
                  <p className="text-[11px] text-destructive">{t('admin.invalidNumber')}</p>
                ) : null}
                {!updateValid &&
                parsedUpdateHours !== null &&
                parsedUpdateLimit !== null ? (
                  <p className="text-[11px] text-destructive">
                    {t('admin.atLeastOneDiscountField')}
                  </p>
                ) : null}
                {updateError ? (
                  <p role="alert" className="text-[11px] text-destructive">
                    {updateError}
                  </p>
                ) : null}
                <Button
                  size="sm"
                  className="w-full"
                  disabled={!updateValid || updateDiscount.isPending}
                  onClick={submitUpdate}
                >
                  {updateDiscount.isPending ? t('common.loading') : t('common.save')}
                </Button>
              </div>

              <Button
                variant="outline"
                size="sm"
                className="mt-4 w-full text-destructive"
                onClick={() => openDelete(shown)}
              >
                <Trash2 className="size-3.5" aria-hidden />
                {t('admin.deleteDiscount')}
              </Button>
            </div>
          )}
        </Sheet>
      ) : null}

      {deleteConfirm ? (
        <ConfirmSheet
          title={t('admin.deleteDiscount')}
          description={t('admin.deleteDiscountDesc', { code: deleteConfirm.discount.code })}
          confirmLabel={t('common.delete')}
          pending={deleteDiscount.isPending}
          destructive
          onConfirm={() =>
            deleteDiscount.mutate({
              id: deleteConfirm.discount.id,
              serial: deleteConfirm.serial,
              intent: JSON.stringify({ discountId: deleteConfirm.discount.id }),
            })
          }
          onClose={() => setDeleteConfirm(null)}
        />
      ) : null}
    </section>
  )
}
