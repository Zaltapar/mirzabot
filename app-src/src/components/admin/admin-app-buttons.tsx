import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  AppWindow,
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
  adminAppButtonCreate,
  adminAppButtonDelete,
  adminAppButtonUpdate,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminAppButtons } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminAppButton } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

/**
 * One stored idempotency key per delete attempt, scoped to
 * `admin-app-button-delete`. A new confirmation sheet bumps the serial (a new
 * distinct attempt); retrying the still-open sheet reuses the key minted for
 * that exact serial+intent, and a successful delete clears it.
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
    const key = persistentIdempotencyKey('admin-app-button-delete', intentKey)
    keysRef.current.set(cacheId, key)
    return key
  }
  const clearAttempt = (serial: number, intent: string): void => {
    keysRef.current.delete(`${serial}|${intent}`)
    clearIdempotencyKey('admin-app-button-delete', JSON.stringify({ serial, intent }))
  }
  return { beginAttempt, attemptKey, clearAttempt }
}

const PAGE_LIMIT = 10

interface AppButtonForm {
  id: number | null
  name: string
  link: string
}

interface AppButtonDeleteConfirm {
  button: AdminAppButton
  serial: number
  intent: string
}

function appButtonErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'name_exists') return t('admin.nameExists')
    if (error.message === 'already_deleted') return t('admin.alreadyDeleted')
  }
  return apiErrorMessage(error, t)
}

/**
 * Content tab app buttons section: searchable/paged list with create/edit
 * sheet and keyed destructive delete ConfirmSheet. Duplicate names and
 * already-deleted deletes are mapped inline and toasted.
 */
export function AdminAppButtons() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(1)
  const [form, setForm] = useState<AppButtonForm | null>(null)
  const [formError, setFormError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<AppButtonDeleteConfirm | null>(null)
  const [deleteError, setDeleteError] = useState('')

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  useEffect(() => {
    setPage(1)
  }, [search])

  const appButtons = useAdminAppButtons(true, {
    q: search,
    page,
    limit: PAGE_LIMIT,
  })
  const rows = appButtons.data?.items ?? []
  const total = appButtons.data?.total ?? rows.length
  const pages = appButtons.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  useEffect(() => {
    const data = appButtons.data
    if (!data) return
    if (data.pages === 0 && page !== 1) {
      setPage(1)
    } else if (data.pages > 0 && page > data.pages) {
      setPage(data.pages)
    }
  }, [appButtons.data, page])

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(appButtonErrorText(error, t))
  }

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const saveButton = useMutation({
    mutationFn: async (v: { form: AppButtonForm }): Promise<void> => {
      const name = v.form.name.trim()
      const link = v.form.link.trim()
      if (v.form.id === null) {
        await adminAppButtonCreate(name, link)
      } else {
        await adminAppButtonUpdate(v.form.id, { name, link })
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
      const message = appButtonErrorText(error, t)
      setFormError(message)
      showError(error)
    },
  })

  const deleteButton = useMutation({
    mutationFn: (v: { id: number; serial: number; intent: string }) =>
      adminAppButtonDelete(v.id, keys.attemptKey(v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
      setDeleteError('')
    },
    onError: (error) => {
      const message = appButtonErrorText(error, t)
      setDeleteError(message)
      showError(error)
    },
  })

  const openCreate = () => {
    haptic.selection()
    setFormError('')
    setForm({ id: null, name: '', link: '' })
  }

  const openEdit = (item: AdminAppButton) => {
    haptic.selection()
    setFormError('')
    setForm({ id: item.id, name: item.name, link: item.link })
  }

  const openDelete = (item: AdminAppButton) => {
    haptic.selection()
    setDeleteError('')
    setDeleteConfirm({
      button: item,
      serial: keys.beginAttempt(),
      intent: JSON.stringify({ buttonId: item.id }),
    })
  }

  const formValid =
    form !== null && form.name.trim().length > 0 && form.link.trim().length > 0

  const submitButton = () => {
    if (!form || !formValid) return
    setFormError('')
    saveButton.mutate({ form })
  }

  return (
    <section className="space-y-3" data-testid="admin-app-buttons">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <AppWindow className="size-4 text-brand" aria-hidden />
          {t('admin.appButtonsTitle')}
        </h2>
        <Button size="sm" data-testid="admin-app-buttons-create" onClick={openCreate}>
          <Plus className="size-4" aria-hidden />
          {t('admin.createAppButton')}
        </Button>
      </div>

      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <Input
          id="admin-app-button-search"
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('admin.searchAppButtons')}
          aria-label={t('common.search')}
          className="h-11 pe-3 ps-9"
        />
      </div>

      {appButtons.isPending ? (
        <ListSkeleton rows={4} />
      ) : appButtons.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(appButtons.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void appButtons.refetch()}
        />
      ) : rows.length === 0 && total === 0 ? (
        <EmptyState
          icon={AppWindow}
          title={t('admin.appButtonsEmpty')}
          description={t('admin.appButtonsEmptyDesc')}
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
                data-testid="admin-app-button-row"
                className="flex items-center justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
              >
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-semibold">{item.name || '—'}</p>
                  <p
                    dir="ltr"
                    className="mt-0.5 truncate text-start font-mono text-[11px] text-muted-foreground"
                  >
                    {item.link || '—'}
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
              disabled={page <= 1 || appButtons.isFetching}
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
              disabled={pages === 0 || page >= pages || appButtons.isFetching}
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
          title={form.id === null ? t('admin.createAppButton') : t('admin.editAppButton')}
          footer={
            <Button
              className="w-full"
              disabled={!formValid || saveButton.isPending}
              onClick={submitButton}
            >
              {saveButton.isPending ? t('common.loading') : t('common.save')}
            </Button>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-app-button-name">{t('admin.appButtonName')}</Label>
              <Input
                id="admin-app-button-name"
                autoComplete="off"
                value={form.name}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, name: event.target.value } : current,
                  )
                }
              />
              {!form.name.trim() ? (
                <p className="text-[11px] text-destructive">
                  {t('admin.appButtonNameRequired')}
                </p>
              ) : null}
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-app-button-link">{t('admin.appButtonLink')}</Label>
              <Input
                id="admin-app-button-link"
                dir="ltr"
                autoComplete="off"
                value={form.link}
                onChange={(event) =>
                  setForm((current) =>
                    current ? { ...current, link: event.target.value } : current,
                  )
                }
              />
              {!form.link.trim() ? (
                <p className="text-[11px] text-destructive">
                  {t('admin.appButtonLinkRequired')}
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
          title={t('admin.deleteAppButton')}
          description={
            deleteError || t('admin.deleteAppButtonDesc', { name: deleteConfirm.button.name })
          }
          confirmLabel={t('common.delete')}
          pending={deleteButton.isPending}
          destructive
          onConfirm={() =>
            deleteButton.mutate({
              id: deleteConfirm.button.id,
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
