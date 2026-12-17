import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Pencil, Plus, Search, Tag, Trash2 } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminCategoryCreate,
  adminCategoryDelete,
  adminCategoryUpdate,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminCategories } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminCategorySummary } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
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
const SLOT_DELETE = 'category-delete'

interface CategoryForm {
  id: number | null
  remark: string
}

interface CategoryDeleteConfirm {
  category: AdminCategorySummary
  serial: number
}

function categoryErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'category_in_use') return t('admin.categoryInUse')
    if (error.message === 'name_exists') return t('admin.nameExists')
  }
  return apiErrorMessage(error, t)
}

/**
 * Catalog categories section: searchable/paged list with create/edit remark
 * sheet and keyed delete ConfirmSheet. A 409 `category_in_use` stays inline
 * in the open confirmation sheet so the admin sees why deletion is refused.
 */
export function AdminCategories() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(1)
  const [form, setForm] = useState<CategoryForm | null>(null)
  const [formError, setFormError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<CategoryDeleteConfirm | null>(null)
  const [deleteError, setDeleteError] = useState('')

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  useEffect(() => {
    setPage(1)
  }, [search])

  const categories = useAdminCategories(true, {
    q: search,
    page,
    limit: PAGE_LIMIT,
  })
  const rows = categories.data?.items ?? []
  const total = categories.data?.total ?? rows.length
  const pages = categories.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(categoryErrorText(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const saveCategory = useMutation({
    mutationFn: async (v: CategoryForm): Promise<void> => {
      if (v.id === null) {
        await adminCategoryCreate(v.remark)
      } else {
        await adminCategoryUpdate(v.id, v.remark)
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
      setFormError(categoryErrorText(error, t))
      showError(error)
    },
  })

  const deleteCategory = useMutation({
    mutationFn: (v: { id: number; serial: number; intent: string }) =>
      adminCategoryDelete(v.id, keys.attemptKey(SLOT_DELETE, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_DELETE, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
      setDeleteError('')
    },
    onError: (error) => {
      setDeleteError(categoryErrorText(error, t))
      showError(error)
    },
  })

  const openCreate = () => {
    haptic.selection()
    setFormError('')
    setForm({ id: null, remark: '' })
  }

  const openEdit = (item: AdminCategorySummary) => {
    haptic.selection()
    setFormError('')
    setForm({ id: item.id, remark: item.remark })
  }

  const openDelete = (item: AdminCategorySummary) => {
    haptic.selection()
    setDeleteError('')
    setDeleteConfirm({
      category: item,
      serial: keys.beginAttempt(SLOT_DELETE),
    })
  }

  const formValid = form !== null && form.remark.trim().length > 0

  const submitCategory = () => {
    if (!form || !formValid) return
    setFormError('')
    saveCategory.mutate({ id: form.id, remark: form.remark.trim() })
  }

  return (
    <section className="space-y-3" data-testid="admin-categories">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Tag className="size-4 text-brand" aria-hidden />
          {t('admin.categoriesTitle')}
        </h2>
        <Button size="sm" data-testid="admin-categories-create" onClick={openCreate}>
          <Plus className="size-4" aria-hidden />
          {t('admin.createCategory')}
        </Button>
      </div>

      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <Input
          id="admin-category-search"
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('admin.searchCategories')}
          aria-label={t('common.search')}
          className="h-11 pe-3 ps-9"
        />
      </div>

      {categories.isPending ? (
        <ListSkeleton rows={3} />
      ) : categories.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(categories.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void categories.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Tag}
          title={t('admin.categoriesEmpty')}
          description={t('admin.categoriesEmptyDesc')}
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
              <li
                key={item.id}
                data-testid="admin-category-row"
                className="flex items-center justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
              >
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-semibold">{item.remark || '—'}</p>
                  <p className="mt-0.5 text-[11px] text-muted-foreground">
                    #{formatNumber(item.id, lang)} · {formatNumber(item.display_order, lang)}
                  </p>
                </div>
                <div className="flex shrink-0 gap-2">
                  <Button variant="outline" size="sm" onClick={() => openEdit(item)}>
                    <Pencil className="size-3.5" aria-hidden />
                    {t('admin.edit')}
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
            ))}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || categories.isFetching}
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
              disabled={pages === 0 || page >= pages || categories.isFetching}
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
          title={form.id === null ? t('admin.createCategory') : t('admin.editCategory')}
          footer={
            <Button
              className="w-full"
              disabled={!formValid || saveCategory.isPending}
              onClick={submitCategory}
            >
              {saveCategory.isPending ? t('common.loading') : t('common.save')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-category-remark">{t('admin.categoryRemark')}</Label>
              <Input
                id="admin-category-remark"
                autoComplete="off"
                value={form.remark}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, remark: event.target.value } : current,
                  )
                }
              />
              {!form.remark.trim() ? (
                <p className="text-[11px] text-destructive">
                  {t('admin.categoryRemarkRequired')}
                </p>
              ) : null}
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
          title={t('admin.deleteCategory')}
          description={
            deleteError ||
            t('admin.deleteCategoryDesc', { remark: deleteConfirm.category.remark })
          }
          confirmLabel={t('common.delete')}
          pending={deleteCategory.isPending}
          destructive
          onConfirm={() =>
            deleteCategory.mutate({
              id: deleteConfirm.category.id,
              serial: deleteConfirm.serial,
              intent: JSON.stringify({ categoryId: deleteConfirm.category.id }),
            })
          }
          onClose={() => {
            setDeleteConfirm(null)
            setDeleteError('')
          }}
        />
      ) : null}
    </section>
  )
}
