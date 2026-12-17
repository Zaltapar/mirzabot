import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  BookOpen,
  ChevronLeft,
  ChevronRight,
  Pencil,
  Plus,
  Search,
  Trash2,
} from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminArticleCreate,
  adminArticleDelete,
  adminArticleUpdate,
  type AdminArticleCreateInput,
  type AdminArticleUpdateInput,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminArticles } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminArticle } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

/**
 * One stored idempotency key per delete attempt, scoped to
 * `admin-article-delete`. A new confirmation sheet bumps the serial (a new
 * distinct attempt); retrying the still-open sheet reuses the key minted for
 * that exact serial+intent, and a successful delete clears it so the same
 * article could later be deleted again as a fresh attempt.
 */
function useAttemptKeys() {
  const serialRef = useRef(0)
  const keysRef = useRef(new Map<string, string>())
  const beginAttempt = (): number => {
    serialRef.current += 1
    return serialRef.current
  }
  const attemptKey = (serial: number, intent: string): string => {
    const cacheId = `${serial}|${intent}`
    const existing = keysRef.current.get(cacheId)
    if (existing) return existing
    const intentKey = JSON.stringify({ serial, intent })
    const key = persistentIdempotencyKey('admin-article-delete', intentKey)
    keysRef.current.set(cacheId, key)
    return key
  }
  const clearAttempt = (serial: number, intent: string): void => {
    keysRef.current.delete(`${serial}|${intent}`)
    clearIdempotencyKey('admin-article-delete', JSON.stringify({ serial, intent }))
  }
  return { beginAttempt, attemptKey, clearAttempt }
}

const PAGE_LIMIT = 10
const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

type ArticleType = 'text' | 'photo' | 'video' | 'document'

const ARTICLE_TYPES: Array<{ value: ArticleType; labelKey: TranslationKey }> = [
  { value: 'text', labelKey: 'admin.articleTypeText' },
  { value: 'photo', labelKey: 'admin.articleTypePhoto' },
  { value: 'video', labelKey: 'admin.articleTypeVideo' },
  { value: 'document', labelKey: 'admin.articleTypeDocument' },
]

function normalizeArticleType(value: string): ArticleType {
  const found = ARTICLE_TYPES.find((option) => option.value === value)
  return found ? found.value : 'text'
}

function articleTypeLabel(value: string, t: TFunction): string {
  return t(
    ARTICLE_TYPES.find((option) => option.value === normalizeArticleType(value))?.labelKey ??
      'admin.articleTypeText',
  )
}

interface ArticleForm {
  id: number | null
  original: AdminArticle | null
  name: string
  category: string
  type_media: ArticleType
  media: string
  description: string
}

interface ArticleDeleteConfirm {
  article: AdminArticle
  serial: number
  intent: string
}

function articleErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'name_exists') return t('admin.nameExists')
    if (error.message === 'already_deleted') return t('admin.alreadyDeleted')
  }
  return apiErrorMessage(error, t)
}

function buildCreateInput(form: ArticleForm): AdminArticleCreateInput {
  const input: AdminArticleCreateInput = {
    name: form.name.trim(),
    type_media: form.type_media,
  }
  const category = form.category.trim()
  if (category) input.category = category
  const media = form.media.trim()
  if (media) input.media = media
  if (form.description.trim()) input.description = form.description
  return input
}

function buildUpdateInput(form: ArticleForm): AdminArticleUpdateInput {
  const original = form.original
  if (!original) return {}
  const updates: AdminArticleUpdateInput = {}
  const name = form.name.trim()
  if (name !== original.name) updates.name = name
  const category = form.category.trim()
  if (category !== original.category) updates.category = category
  if (form.type_media !== normalizeArticleType(original.type_media)) {
    updates.type_media = form.type_media
  }
  const media = form.media.trim()
  if (media !== original.media) updates.media = media
  if (form.description !== original.description) updates.description = form.description
  return updates
}

/**
 * Content tab education articles section: searchable, category-filterable
 * and paged list with create/edit sheet and keyed destructive delete
 * ConfirmSheet. Updates send only changed fields (so an emptied description
 * or category can be cleared); media/type rules and duplicate names are
 * validated by the server and mapped inline/toast.
 */
export function AdminArticles() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [query, setQuery] = useState('')
  const [categoryQuery, setCategoryQuery] = useState('')
  const [page, setPage] = useState(1)
  const [form, setForm] = useState<ArticleForm | null>(null)
  const [formError, setFormError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<ArticleDeleteConfirm | null>(null)
  const [deleteError, setDeleteError] = useState('')

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  const categoryFilter = useDebouncedValue(categoryQuery.trim(), 300)
  useEffect(() => {
    setPage(1)
  }, [search, categoryFilter])

  const articles = useAdminArticles(true, {
    q: search,
    category: categoryFilter,
    page,
    limit: PAGE_LIMIT,
  })
  const rows = articles.data?.items ?? []
  const total = articles.data?.total ?? rows.length
  const pages = articles.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  useEffect(() => {
    const data = articles.data
    if (!data) return
    if (data.pages === 0 && page !== 1) {
      setPage(1)
    } else if (data.pages > 0 && page > data.pages) {
      setPage(data.pages)
    }
  }, [articles.data, page])

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(articleErrorText(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const saveArticle = useMutation({
    mutationFn: async (v: { form: ArticleForm }): Promise<void> => {
      if (v.form.id === null) {
        await adminArticleCreate(buildCreateInput(v.form))
      } else {
        await adminArticleUpdate(v.form.id, buildUpdateInput(v.form))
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
      const message = articleErrorText(error, t)
      setFormError(message)
      showError(error)
    },
  })

  const deleteArticle = useMutation({
    mutationFn: (v: { id: number; serial: number; intent: string }) =>
      adminArticleDelete(v.id, keys.attemptKey(v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
      setDeleteError('')
    },
    onError: (error) => {
      const message = articleErrorText(error, t)
      setDeleteError(message)
      showError(error)
    },
  })

  const openCreate = () => {
    haptic.selection()
    setFormError('')
    setForm({
      id: null,
      original: null,
      name: '',
      category: '',
      type_media: 'text',
      media: '',
      description: '',
    })
  }

  const openEdit = (item: AdminArticle) => {
    haptic.selection()
    setFormError('')
    setForm({
      id: item.id,
      original: item,
      name: item.name,
      category: item.category,
      type_media: normalizeArticleType(item.type_media),
      media: item.media,
      description: item.description,
    })
  }

  const openDelete = (item: AdminArticle) => {
    haptic.selection()
    setDeleteError('')
    setDeleteConfirm({
      article: item,
      serial: keys.beginAttempt(),
      intent: JSON.stringify({ articleId: item.id }),
    })
  }

  const formValid =
    form !== null &&
    form.name.trim().length > 0 &&
    (form.original === null || Object.keys(buildUpdateInput(form)).length > 0)

  const submitArticle = () => {
    if (!form || !formValid) return
    setFormError('')
    saveArticle.mutate({ form })
  }

  return (
    <section className="space-y-3" data-testid="admin-articles">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <BookOpen className="size-4 text-brand" aria-hidden />
          {t('admin.articlesTitle')}
        </h2>
        <Button size="sm" data-testid="admin-articles-create" onClick={openCreate}>
          <Plus className="size-4" aria-hidden />
          {t('admin.createArticle')}
        </Button>
      </div>

      <div className="grid gap-2 sm:grid-cols-2">
        <div className="relative">
          <Search
            className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden
          />
          <Input
            id="admin-article-search"
            type="search"
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder={t('admin.searchArticles')}
            aria-label={t('common.search')}
            className="h-11 pe-3 ps-9"
          />
        </div>
        <Input
          id="admin-article-category-filter"
          type="search"
          value={categoryQuery}
          onChange={(event) => setCategoryQuery(event.target.value)}
          placeholder={t('admin.articleCategoryFilter')}
          aria-label={t('admin.articleCategoryFilter')}
          className="h-11"
        />
      </div>

      {articles.isPending ? (
        <ListSkeleton rows={4} />
      ) : articles.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(articles.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void articles.refetch()}
        />
      ) : rows.length === 0 && total === 0 ? (
        <EmptyState
          icon={BookOpen}
          title={t('admin.articlesEmpty')}
          description={t('admin.articlesEmptyDesc')}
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
                data-testid="admin-article-row"
                className="flex items-center justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
              >
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-semibold">{item.name || '—'}</p>
                  <p className="mt-0.5 flex flex-wrap items-center gap-x-2 text-[11px] text-muted-foreground">
                    <span>{item.category || '—'}</span>
                    <span aria-hidden>·</span>
                    <span>{articleTypeLabel(item.type_media, t)}</span>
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
              disabled={page <= 1 || articles.isFetching}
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
              disabled={pages === 0 || page >= pages || articles.isFetching}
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
          title={form.id === null ? t('admin.createArticle') : t('admin.editArticle')}
          footer={
            <Button
              className="w-full"
              disabled={!formValid || saveArticle.isPending}
              onClick={submitArticle}
            >
              {saveArticle.isPending ? t('common.loading') : t('common.save')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-article-name">{t('admin.articleName')}</Label>
              <Input
                id="admin-article-name"
                autoComplete="off"
                value={form.name}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, name: event.target.value } : current,
                  )
                }
              />
              {!form.name.trim() ? (
                <p className="text-[11px] text-destructive">{t('admin.articleNameRequired')}</p>
              ) : null}
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-article-category">{t('admin.articleCategory')}</Label>
              <Input
                id="admin-article-category"
                autoComplete="off"
                value={form.category}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, category: event.target.value } : current,
                  )
                }
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-article-type">{t('admin.articleType')}</Label>
              <select
                id="admin-article-type"
                className={SELECT_CLASS}
                value={form.type_media}
                onChange={(event) =>
                  setForm((current) =>
                    current
                      ? { ...current, type_media: event.target.value as ArticleType }
                      : current,
                  )
                }
              >
                {ARTICLE_TYPES.map((option) => (
                  <option key={option.value} value={option.value}>
                    {t(option.labelKey)}
                  </option>
                ))}
              </select>
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-article-media">{t('admin.articleMedia')}</Label>
              <Input
                id="admin-article-media"
                dir="ltr"
                autoComplete="off"
                value={form.media}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, media: event.target.value } : current,
                  )
                }
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-article-description">{t('admin.articleDescription')}</Label>
              <Textarea
                id="admin-article-description"
                value={form.description}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, description: event.target.value } : current,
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
          title={t('admin.deleteArticle')}
          description={
            deleteError || t('admin.deleteArticleDesc', { name: deleteConfirm.article.name })
          }
          confirmLabel={t('common.delete')}
          pending={deleteArticle.isPending}
          destructive
          onConfirm={() =>
            deleteArticle.mutate({
              id: deleteConfirm.article.id,
              serial: deleteConfirm.serial,
              intent: deleteConfirm.intent,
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
