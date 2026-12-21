import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  ChevronLeft,
  ChevronRight,
  Package,
  Pencil,
  Plus,
  Search,
  Trash2,
} from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminProductCreate,
  adminProductDelete,
  adminProductToggle,
  adminProductUpdate,
  adminProductsGroupPrice,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminProducts } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminProductSummary } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label, Textarea } from '../ui/input'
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
const SLOT_DELETE = 'product-delete'
const SLOT_GROUP_PRICE = 'products-group-price'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

interface ProductForm {
  id: number | null
  name: string
  price: string
  volume: string
  service_time: string
  location: string
  agent: string
  note: string
  data_limit_reset: string
  category: string
}

interface ProductSaveVars {
  form: ProductForm
  price?: number
  volume?: number
  serviceTime?: number
}

interface GroupPriceForm {
  panel_name: string
  agent: string
  direction: 'increase' | 'decrease'
  mode: 'static' | 'percent'
  amount: string
}

interface GroupPriceConfirm {
  panel_name: string
  agent: string
  direction: 'increase' | 'decrease'
  mode: 'static' | 'percent'
  amount: number
  serial: number
  intent: string
}

interface ProductDeleteConfirm {
  product: AdminProductSummary
  serial: number
}

function parseOptionalNonNegative(value: string): number | undefined | null {
  const trimmed = value.trim()
  if (!trimmed) return undefined
  return parseIntegerInput(trimmed)
}

function productErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError && error.message === 'name_exists') {
    return t('admin.nameExists')
  }
  return apiErrorMessage(error, t)
}

/**
 * Catalog products section: searchable/paged list with create/edit sheet,
 * sale/first-purchase toggles, keyed destructive delete and keyed bulk
 * group-price sheet. Panel values always submit `name_panel`, never the
 * panel code: product location may target `/all`, while group price requires
 * a concrete panel. Category values submit `category.remark`.
 */
export function AdminProducts() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(1)
  const [form, setForm] = useState<ProductForm | null>(null)
  const [formError, setFormError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<ProductDeleteConfirm | null>(null)
  const [groupForm, setGroupForm] = useState<GroupPriceForm | null>(null)
  const [groupConfirm, setGroupConfirm] = useState<GroupPriceConfirm | null>(null)

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  useEffect(() => {
    setPage(1)
  }, [search])

  const products = useAdminProducts(true, {
    q: search,
    page,
    limit: PAGE_LIMIT,
  })
  const rows = products.data?.items ?? []
  const panels = products.data?.panels ?? []
  const categories = products.data?.categories ?? []
  const total = products.data?.total ?? rows.length
  const pages = products.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(productErrorText(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const saveProduct = useMutation({
    mutationFn: async (v: ProductSaveVars): Promise<void> => {
      const input = {
        name: v.form.name.trim(),
        price: v.price,
        volume: v.volume,
        service_time: v.serviceTime,
        location: v.form.location,
        agent: v.form.agent,
        note: v.form.note,
        data_limit_reset: v.form.data_limit_reset,
        category: v.form.category,
      }
      if (v.form.id === null) {
        await adminProductCreate(input)
      } else {
        await adminProductUpdate(v.form.id, input)
      }
    },
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setForm(null)
      setFormError('')
    },
    onError: (error) => {
      setFormError(productErrorText(error, t))
      showError(error)
    },
  })

  const toggleProduct = useMutation({
    mutationFn: (v: { id: number; field: 'sale' | 'first_purchase'; enabled: boolean }) =>
      adminProductToggle(v.id, v.field, v.enabled),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: showError,
  })

  const deleteProduct = useMutation({
    mutationFn: (v: { id: number; serial: number; intent: string }) =>
      adminProductDelete(v.id, keys.attemptKey(SLOT_DELETE, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_DELETE, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
    },
    onError: showError,
  })

  const groupPrice = useMutation({
    mutationFn: (v: GroupPriceConfirm) =>
      adminProductsGroupPrice(
        {
          panel_name: v.panel_name,
          agent: v.agent,
          direction: v.direction,
          mode: v.mode,
          amount: v.amount,
        },
        keys.attemptKey(SLOT_GROUP_PRICE, v.serial, v.intent),
      ),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_GROUP_PRICE, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setGroupConfirm(null)
      setGroupForm(null)
    },
    onError: showError,
  })

  const openCreate = () => {
    haptic.selection()
    setFormError('')
    setForm({
      id: null,
      name: '',
      price: '',
      volume: '',
      service_time: '',
      location: panels[0]?.name ?? '/all',
      agent: 'f',
      note: '',
      data_limit_reset: '',
      category: '',
    })
  }

  const openEdit = (item: AdminProductSummary) => {
    haptic.selection()
    setFormError('')
    setForm({
      id: item.id,
      name: item.name,
      price: String(item.price),
      volume: String(item.volume),
      service_time: String(item.service_time),
      location: item.location || panels[0]?.name || '/all',
      agent: item.agent || 'f',
      note: item.note,
      data_limit_reset: item.data_limit_reset,
      category: item.category ?? '',
    })
  }

  const openDelete = (item: AdminProductSummary) => {
    haptic.selection()
    setDeleteConfirm({
      product: item,
      serial: keys.beginAttempt(SLOT_DELETE),
    })
  }

  const openGroupPrice = () => {
    if (panels.length === 0) return
    haptic.selection()
    setGroupForm({
      panel_name: panels[0]?.name ?? '',
      agent: 'f',
      direction: 'increase',
      mode: 'static',
      amount: '',
    })
  }

  const formPrice = form ? parseOptionalNonNegative(form.price) : undefined
  const formVolume = form ? parseOptionalNonNegative(form.volume) : undefined
  const formServiceTime = form ? parseOptionalNonNegative(form.service_time) : undefined
  const editNumbersRequired = form !== null && form.id !== null
  const formValid =
    form !== null &&
    form.name.trim().length > 0 &&
    formPrice !== null &&
    formVolume !== null &&
    formServiceTime !== null &&
    (!editNumbersRequired ||
      (formPrice !== undefined && formVolume !== undefined && formServiceTime !== undefined))

  const submitProduct = () => {
    if (!form || !formValid) return
    const price = parseOptionalNonNegative(form.price)
    const volume = parseOptionalNonNegative(form.volume)
    const serviceTime = parseOptionalNonNegative(form.service_time)
    if (price === null || volume === null || serviceTime === null) return
    if (
      form.id !== null &&
      (price === undefined || volume === undefined || serviceTime === undefined)
    ) {
      return
    }
    setFormError('')
    saveProduct.mutate({
      form,
      price: price ?? undefined,
      volume: volume ?? undefined,
      serviceTime: serviceTime ?? undefined,
    })
  }

  const parsedGroupAmount = groupForm ? parseIntegerInput(groupForm.amount) : null
  const groupModeConflict =
    groupForm !== null && groupForm.direction === 'decrease' && groupForm.mode === 'percent'
  const groupFormValid =
    groupForm !== null &&
    panels.some((panel) => panel.name === groupForm.panel_name) &&
    parsedGroupAmount !== null &&
    parsedGroupAmount > 0 &&
    !groupModeConflict

  const openGroupConfirm = () => {
    if (
      !groupForm ||
      !panels.some((panel) => panel.name === groupForm.panel_name) ||
      parsedGroupAmount === null ||
      parsedGroupAmount <= 0 ||
      groupModeConflict
    ) {
      return
    }
    const intent = JSON.stringify({
      panel_name: groupForm.panel_name,
      agent: groupForm.agent,
      direction: groupForm.direction,
      mode: groupForm.mode,
      amount: parsedGroupAmount,
    })
    setGroupConfirm({
      panel_name: groupForm.panel_name,
      agent: groupForm.agent,
      direction: groupForm.direction,
      mode: groupForm.mode,
      amount: parsedGroupAmount,
      serial: keys.beginAttempt(SLOT_GROUP_PRICE),
      intent,
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-products">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-sm font-semibold">{t('admin.productsTitle')}</h2>
        <div className="flex flex-wrap gap-2">
          <Button
            variant="outline"
            size="sm"
            data-testid="admin-products-group-price"
            disabled={panels.length === 0}
            onClick={openGroupPrice}
          >
            {t('admin.groupPrice')}
          </Button>
          <Button size="sm" data-testid="admin-products-create" onClick={openCreate}>
            <Plus className="size-4" aria-hidden />
            {t('admin.createProduct')}
          </Button>
        </div>
      </div>

      {!products.isPending && panels.length === 0 ? (
        <p className="text-[11px] text-muted-foreground" data-testid="admin-products-group-price-empty">
          {t('admin.groupPriceNoPanels')}
        </p>
      ) : null}

      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <Input
          id="admin-product-search"
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('admin.searchProducts')}
          aria-label={t('common.search')}
          className="h-11 pe-3 ps-9"
        />
      </div>

      {products.isPending ? (
        <ListSkeleton rows={4} />
      ) : products.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(products.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void products.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Package}
          title={t('admin.productsEmpty')}
          description={t('admin.productsEmptyDesc')}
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
              const saleActive = item.status.trim().toLowerCase() === 'active'
              return (
                <li
                  key={item.id}
                  data-testid="admin-product-row"
                  className="rounded-2xl border border-border bg-card p-3 shadow-sm"
                >
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-sm font-semibold">{item.name || '—'}</p>
                      <p className="mt-0.5 truncate font-mono text-[11px] text-muted-foreground">
                        {item.code || '—'} · {item.location || '—'}
                        {item.category ? ` · ${item.category}` : ''}
                      </p>
                    </div>
                    <Amount value={item.price} className="shrink-0 text-sm font-bold" />
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-1.5 text-[11px] text-muted-foreground">
                    <Badge variant={saleActive ? 'success' : 'muted'}>
                      {t('admin.productSale')}
                    </Badge>
                    {item.one_buy ? (
                      <Badge variant="default">{t('admin.firstPurchase')}</Badge>
                    ) : null}
                    <span>{t('admin.agent')}: {item.agent || '—'}</span>
                    <span>{t('admin.volume')}: {formatNumber(item.volume, lang)}</span>
                    <span>{t('admin.serviceTime')}: {formatNumber(item.service_time, lang)}</span>
                  </div>
                  <div className="mt-2 flex flex-wrap gap-2">
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => openEdit(item)}
                    >
                      <Pencil className="size-3.5" aria-hidden />
                      {t('admin.edit')}
                    </Button>
                    <Button
                      variant="outline"
                      size="sm"
                      disabled={toggleProduct.isPending}
                      onClick={() => {
                        haptic.selection()
                        toggleProduct.mutate({
                          id: item.id,
                          field: 'sale',
                          enabled: !saleActive,
                        })
                      }}
                    >
                      {saleActive ? t('admin.disableSale') : t('admin.enableSale')}
                    </Button>
                    <Button
                      variant="outline"
                      size="sm"
                      disabled={toggleProduct.isPending}
                      onClick={() => {
                        haptic.selection()
                        toggleProduct.mutate({
                          id: item.id,
                          field: 'first_purchase',
                          enabled: !item.one_buy,
                        })
                      }}
                    >
                      {item.one_buy
                        ? t('admin.disableFirstPurchase')
                        : t('admin.enableFirstPurchase')}
                    </Button>
                    <Button
                      variant="outline"
                      size="sm"
                      className="text-destructive"
                      onClick={() => openDelete(item)}
                    >
                      <Trash2 className="size-3.5" aria-hidden />
                      {t('common.delete')}
                    </Button>
                  </div>
                </li>
              )
            })}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || products.isFetching}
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
              disabled={pages === 0 || page >= pages || products.isFetching}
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

      {form ? (
        <Sheet
          open
          onClose={() => {
            setForm(null)
            setFormError('')
          }}
          title={form.id === null ? t('admin.createProduct') : t('admin.editProduct')}
          footer={
            <Button
              className="w-full"
              disabled={!formValid || saveProduct.isPending}
              onClick={submitProduct}
            >
              {saveProduct.isPending ? t('common.loading') : t('common.save')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-product-name">{t('admin.productName')}</Label>
              <Input
                id="admin-product-name"
                autoComplete="off"
                value={form.name}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, name: event.target.value } : current,
                  )
                }
              />
              {!form.name.trim() ? (
                <p className="text-[11px] text-destructive">{t('admin.productNameRequired')}</p>
              ) : null}
            </div>
            <div className="grid grid-cols-3 gap-2">
              <div className="space-y-1">
                <div className="flex items-center gap-1">
                  <Label htmlFor="admin-product-price">{t('admin.price')}</Label>
                  <HelpMark
                    label={t('help.product.pricing.title')}
                    title={t('help.product.pricing.title')}
                  >
                    {t('help.product.pricing.body')}
                  </HelpMark>
                </div>
                <Input
                  id="admin-product-price"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.price}
                  onChange={(event) =>
                    setForm((current) =>
                      current ? { ...current, price: event.target.value } : current,
                    )
                  }
                />
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-product-volume">{t('admin.volume')}</Label>
                <Input
                  id="admin-product-volume"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.volume}
                  onChange={(event) =>
                    setForm((current) =>
                      current ? { ...current, volume: event.target.value } : current,
                    )
                  }
                />
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-product-service-time">{t('admin.serviceTime')}</Label>
                <Input
                  id="admin-product-service-time"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={form.service_time}
                  onChange={(event) =>
                    setForm((current) =>
                      current ? { ...current, service_time: event.target.value } : current,
                    )
                  }
                />
              </div>
            </div>
            {formPrice === null || formVolume === null || formServiceTime === null ? (
              <p className="text-[11px] text-destructive">{t('admin.invalidNumber')}</p>
            ) : editNumbersRequired &&
              (formPrice === undefined ||
                formVolume === undefined ||
                formServiceTime === undefined) ? (
              <p className="text-[11px] text-destructive">
                {t('admin.productNumbersRequired')}
              </p>
            ) : null}
            <div className="space-y-1">
              <Label htmlFor="admin-product-location">{t('admin.location')}</Label>
              <select
                id="admin-product-location"
                className={SELECT_CLASS}
                value={form.location}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, location: event.target.value } : current,
                  )
                }
              >
                <option value="/all">{t('admin.allLocations')}</option>
                {panels.map((panel) => (
                  <option key={panel.name} value={panel.name}>
                    {panel.name}
                  </option>
                ))}
              </select>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-product-agent">{t('admin.agent')}</Label>
                <select
                  id="admin-product-agent"
                  className={SELECT_CLASS}
                  value={form.agent}
                  onChange={(event) =>
                    setForm((current) =>
                      current ? { ...current, agent: event.target.value } : current,
                    )
                  }
                >
                  <option value="f">f</option>
                  <option value="n">n</option>
                  <option value="n2">n2</option>
                </select>
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-product-category">{t('admin.category')}</Label>
                <select
                  id="admin-product-category"
                  className={SELECT_CLASS}
                  value={form.category}
                  onChange={(event) =>
                    setForm((current) =>
                      current ? { ...current, category: event.target.value } : current,
                    )
                  }
                >
                  <option value="">{t('admin.noCategory')}</option>
                  {categories.map((category) => (
                    <option key={category.id} value={category.remark}>
                      {category.remark}
                    </option>
                  ))}
                </select>
              </div>
            </div>
            <div className="space-y-1">
              <div className="flex items-center gap-1">
                <Label htmlFor="admin-product-data-limit-reset">{t('admin.dataLimitReset')}</Label>
                <HelpMark
                  label={t('help.product.limits.title')}
                  title={t('help.product.limits.title')}
                >
                  {t('help.product.limits.body')}
                </HelpMark>
              </div>
              <Input
                id="admin-product-data-limit-reset"
                autoComplete="off"
                value={form.data_limit_reset}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, data_limit_reset: event.target.value } : current,
                  )
                }
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-product-note">{t('admin.note')}</Label>
              <Textarea
                id="admin-product-note"
                value={form.note}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, note: event.target.value } : current,
                  )
                }
              />
            </div>
            {formError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {formError}
              </p>
            ) : null}
          </div>
        </Sheet>
      ) : null}

      {deleteConfirm ? (
        <ConfirmSheet
          title={t('admin.deleteProduct')}
          description={t('admin.deleteProductDesc', { name: deleteConfirm.product.name })}
          confirmLabel={t('common.delete')}
          pending={deleteProduct.isPending}
          destructive
          onConfirm={() =>
            deleteProduct.mutate({
              id: deleteConfirm.product.id,
              serial: deleteConfirm.serial,
              intent: JSON.stringify({ productId: deleteConfirm.product.id }),
            })
          }
          onClose={() => setDeleteConfirm(null)}
        />
      ) : null}

      {groupForm ? (
        <Sheet
          open
          onClose={() => setGroupForm(null)}
          title={t('admin.groupPrice')}
          footer={
            <Button
              className="w-full"
              disabled={!groupFormValid || groupPrice.isPending}
              onClick={openGroupConfirm}
            >
              {t('admin.groupPriceConfirm')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-group-panel">{t('admin.panel')}</Label>
              <select
                id="admin-group-panel"
                className={SELECT_CLASS}
                value={groupForm.panel_name}
                onChange={(event) =>
                  setGroupForm((current) =>
                    current ? { ...current, panel_name: event.target.value } : current,
                  )
                }
              >
                {panels.map((panel) => (
                  <option key={panel.name} value={panel.name}>
                    {panel.name}
                  </option>
                ))}
              </select>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-group-agent">{t('admin.agent')}</Label>
                <select
                  id="admin-group-agent"
                  className={SELECT_CLASS}
                  value={groupForm.agent}
                  onChange={(event) =>
                    setGroupForm((current) =>
                      current ? { ...current, agent: event.target.value } : current,
                    )
                  }
                >
                  <option value="f">f</option>
                  <option value="n">n</option>
                  <option value="n2">n2</option>
                </select>
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-group-direction">{t('admin.groupPriceDirection')}</Label>
                <select
                  id="admin-group-direction"
                  className={SELECT_CLASS}
                  value={groupForm.direction}
                  onChange={(event) => {
                    const direction = event.target.value as 'increase' | 'decrease'
                    setGroupForm((current) =>
                      current
                        ? {
                            ...current,
                            direction,
                            mode: direction === 'decrease' ? 'static' : current.mode,
                          }
                        : current,
                    )
                  }}
                >
                  <option value="increase">{t('admin.directionIncrease')}</option>
                  <option value="decrease">{t('admin.directionDecrease')}</option>
                </select>
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div className="space-y-1">
                <Label htmlFor="admin-group-mode">{t('admin.groupPriceMode')}</Label>
                <select
                  id="admin-group-mode"
                  className={SELECT_CLASS}
                  value={groupForm.mode}
                  onChange={(event) =>
                    setGroupForm((current) =>
                      current
                        ? { ...current, mode: event.target.value as 'static' | 'percent' }
                        : current,
                    )
                  }
                >
                  <option value="static">{t('admin.modeStatic')}</option>
                  <option value="percent" disabled={groupForm.direction === 'decrease'}>
                    {t('admin.modePercent')}
                  </option>
                </select>
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-group-amount">{t('admin.amount')}</Label>
                <Input
                  id="admin-group-amount"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={groupForm.amount}
                  onChange={(event) =>
                    setGroupForm((current) =>
                      current ? { ...current, amount: event.target.value } : current,
                    )
                  }
                />
              </div>
            </div>
            {groupModeConflict ? (
              <p className="text-[11px] text-destructive">
                {t('admin.groupPricePercentDecrease')}
              </p>
            ) : null}
            {groupForm.amount.trim() !== '' &&
            (parsedGroupAmount === null || parsedGroupAmount <= 0) ? (
              <p className="text-[11px] text-destructive">{t('admin.amountPositive')}</p>
            ) : null}
          </div>
        </Sheet>
      ) : null}

      {groupConfirm ? (
        <ConfirmSheet
          title={t('admin.groupPrice')}
          description={t('admin.groupPriceDesc', {
            panel: groupConfirm.panel_name,
            agent: groupConfirm.agent,
            direction:
              groupConfirm.direction === 'increase'
                ? t('admin.directionIncrease')
                : t('admin.directionDecrease'),
            amount: formatNumber(groupConfirm.amount, lang),
            mode: groupConfirm.mode === 'percent' ? t('admin.modePercent') : t('admin.modeStatic'),
          })}
          confirmLabel={t('admin.groupPriceConfirm')}
          pending={groupPrice.isPending}
          destructive
          onConfirm={() => groupPrice.mutate(groupConfirm)}
          onClose={() => setGroupConfirm(null)}
        />
      ) : null}
    </section>
  )
}
