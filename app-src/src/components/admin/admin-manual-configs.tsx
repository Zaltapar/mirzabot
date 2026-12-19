import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Pencil, Trash2 } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminManualConfigAdd,
  adminManualConfigDelete,
  adminManualConfigUpdate,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminManualConfigs } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminManualConfigItem } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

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

const SLOT_ADD = 'manual-config-add'
const SLOT_DELETE = 'manual-config-delete'
const SLOT_UPDATE = 'manual-config-update'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

interface AttemptTarget {
  item: AdminManualConfigItem
  serial: number
}

interface AddVars {
  serial: number
  intent: string
  panel: string
  product: string
  text: string
}

interface EditVars {
  id: number
  serial: number
  intent: string
  text: string
}

interface DeleteVars {
  id: number
  serial: number
  intent: string
}

function manualConfigErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    // Message checks run first: a 404/409 also maps to code `invalid`.
    if (error.message === 'conflict') return t('admin.manualConfigsConflict')
    if (error.message === 'not_found') return t('admin.manualConfigsNotFound')
    if (error.code === 'invalid') return t('admin.manualConfigsInvalid')
  }
  return apiErrorMessage(error, t)
}

/**
 * Catalog tab: Manualsale config inventory of one panel with a paged list,
 * keyed add form and keyed edit/delete sheets. The stored config text is
 * write-only (the list never returns it), so the edit sheet only accepts a
 * replacement content. Sold records stay visible but locked.
 */
export function AdminManualConfigs() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [panelName, setPanelName] = useState('')
  const [page, setPage] = useState(1)
  const [addProduct, setAddProduct] = useState('')
  const [addText, setAddText] = useState('')
  const [addSerial, setAddSerial] = useState(0)
  const [editTarget, setEditTarget] = useState<AttemptTarget | null>(null)
  const [editText, setEditText] = useState('')
  const [editError, setEditError] = useState('')
  const [deleteTarget, setDeleteTarget] = useState<AttemptTarget | null>(null)
  const [confirmError, setConfirmError] = useState('')

  const configs = useAdminManualConfigs(true, panelName, page)
  const panels = configs.data?.panels ?? []
  const products = configs.data?.products ?? []
  const rows = configs.data?.items ?? []

  useEffect(() => {
    if (panelName === '' && panels.length > 0) setPanelName(panels[0].name)
  }, [panelName, panels])

  useEffect(() => {
    // Deleting the last row of a later page must not strand the admin there.
    if (!configs.data) return
    const pages = configs.data.pages
    if (pages > 0 && page > pages) setPage(Math.max(1, pages))
  }, [configs.data, page])

  useEffect(() => {
    if (addProduct !== '' && !products.some((product) => product.code === addProduct)) {
      setAddProduct('')
    }
  }, [addProduct, products])

  const invalidate = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin', 'manual-configs'] })
  }

  const closeEdit = () => {
    setEditTarget(null)
    setEditError('')
  }

  const add = useMutation({
    mutationFn: (v: AddVars) =>
      adminManualConfigAdd(v.panel, v.product, v.text, keys.attemptKey(SLOT_ADD, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_ADD, v.serial, v.intent)
      setAddSerial(0)
      setAddText('')
      haptic.notification('success')
      toast.success(t('admin.manualConfigsAdded'))
      invalidate()
    },
    onError: (error) => {
      const message = manualConfigErrorText(error, t)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const update = useMutation({
    mutationFn: (v: EditVars) =>
      adminManualConfigUpdate(v.id, v.text, keys.attemptKey(SLOT_UPDATE, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_UPDATE, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.manualConfigsUpdated'))
      closeEdit()
      invalidate()
    },
    onError: (error) => {
      const message = manualConfigErrorText(error, t)
      setEditError(message)
      haptic.notification('error')
      toast.error(message)
      if (error instanceof ApiError && (error.message === 'conflict' || error.message === 'not_found')) {
        invalidate()
      }
    },
  })

  const remove = useMutation({
    mutationFn: (v: DeleteVars) =>
      adminManualConfigDelete(v.id, keys.attemptKey(SLOT_DELETE, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_DELETE, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.manualConfigsDeleted'))
      setDeleteTarget(null)
      setConfirmError('')
      invalidate()
    },
    onError: (error) => {
      const message = manualConfigErrorText(error, t)
      setConfirmError(message)
      haptic.notification('error')
      toast.error(message)
      if (error instanceof ApiError && (error.message === 'conflict' || error.message === 'not_found')) {
        invalidate()
      }
    },
  })

  const resetAddAttempt = () => {
    setAddSerial(0)
  }

  const submitAdd = () => {
    if (panelName === '') return
    const serial = addSerial || keys.beginAttempt(SLOT_ADD)
    if (!addSerial) setAddSerial(serial)
    add.mutate({
      serial,
      intent: JSON.stringify({ panel_name: panelName, product_code: addProduct, configs: addText }),
      panel: panelName,
      product: addProduct,
      text: addText,
    })
  }

  const openEdit = (item: AdminManualConfigItem) => {
    haptic.selection()
    setEditText('')
    setEditError('')
    setEditTarget({ item, serial: keys.beginAttempt(SLOT_UPDATE) })
  }

  const submitEdit = () => {
    if (!editTarget) return
    const id = editTarget.item.id
    update.mutate({
      id,
      serial: editTarget.serial,
      intent: JSON.stringify({ config_id: id, content: editText }),
      text: editText,
    })
  }

  const openDelete = (item: AdminManualConfigItem) => {
    haptic.selection()
    setConfirmError('')
    setEditError('')
    setDeleteTarget({ item, serial: keys.beginAttempt(SLOT_DELETE) })
  }

  const pages = configs.data?.pages ?? 0
  const showPagination = !(pages <= 1 && page === 1)

  return (
    <section className="space-y-3" data-testid="admin-manual-configs">
      <div>
        <h2 className="text-sm font-semibold">{t('admin.manualConfigsTitle')}</h2>
        <p className="text-[11px] text-muted-foreground">{t('admin.manualConfigsDesc')}</p>
      </div>

      {configs.isPending ? (
        <ListSkeleton rows={3} />
      ) : configs.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(configs.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void configs.refetch()}
        />
      ) : (
        <>
          <div className="space-y-1">
            <Label htmlFor="admin-manual-configs-panel">{t('admin.manualConfigsPanel')}</Label>
            <select
              id="admin-manual-configs-panel"
              data-testid="admin-manual-configs-panel"
              className={SELECT_CLASS}
              value={panelName}
              onChange={(event) => {
                haptic.selection()
                setPanelName(event.target.value)
                setAddProduct('')
                setAddSerial(0)
                setPage(1)
              }}
            >
              {panels.map((panel) => (
                <option key={panel.code} value={panel.name}>
                  {panel.name}
                </option>
              ))}
            </select>
          </div>

          {rows.length === 0 ? (
            <EmptyState title={t('admin.manualConfigsEmpty')} />
          ) : (
            <>
              <ul className="space-y-2">
                {rows.map((item) => {
                  const locked = item.sold
                  return (
                    <li
                      key={item.id}
                      data-testid="admin-manual-config-row"
                      className="rounded-2xl border border-border bg-card p-3 shadow-sm"
                    >
                      <p className="truncate text-sm font-semibold">
                        #{item.id} · {item.name}
                      </p>
                      <p className="mt-0.5 truncate font-mono text-[11px] text-muted-foreground">
                        {item.product_code}
                      </p>
                      <div className="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-muted-foreground">
                        <Badge variant="muted">{item.status}</Badge>
                        {item.sold ? (
                          <Badge variant="warning">{t('admin.manualConfigsSold')}</Badge>
                        ) : null}
                      </div>
                      <div className="mt-2 flex flex-wrap gap-2">
                        <Button
                          variant="outline"
                          size="sm"
                          data-testid="admin-manual-config-edit"
                          disabled={locked || update.isPending}
                          title={locked ? t('admin.manualConfigsLocked') : undefined}
                          onClick={() => openEdit(item)}
                        >
                          <Pencil className="size-3.5" aria-hidden />
                          {t('admin.manualConfigsEdit')}
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
                          className="text-destructive"
                          data-testid="admin-manual-config-delete"
                          disabled={locked || remove.isPending}
                          title={locked ? t('admin.manualConfigsLocked') : undefined}
                          onClick={() => openDelete(item)}
                        >
                          <Trash2 className="size-3.5" aria-hidden />
                          {t('admin.manualConfigsDelete')}
                        </Button>
                      </div>
                    </li>
                  )
                })}
              </ul>

              {showPagination ? (
                <div className="flex items-center justify-between gap-2">
                  <Button
                    variant="outline"
                    size="sm"
                    disabled={page <= 1 || configs.isFetching}
                    onClick={() => {
                      haptic.selection()
                      setPage((value) => Math.max(1, value - 1))
                    }}
                  >
                    <ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />
                    {t('common.prev')}
                  </Button>
                  <span className="text-[11px] text-muted-foreground">
                    {t('admin.manualConfigsPageInfo', {
                      page: configs.data?.page ?? 1,
                      pages: configs.data?.pages ?? 0,
                    })}
                  </span>
                  <Button
                    variant="outline"
                    size="sm"
                    disabled={pages === 0 || page >= pages || configs.isFetching}
                    onClick={() => {
                      haptic.selection()
                      if (pages > 0) setPage((value) => Math.min(pages, value + 1))
                    }}
                  >
                    {t('common.next')}
                    <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
                  </Button>
                </div>
              ) : null}
            </>
          )}

          <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <div className="space-y-1">
              <Label htmlFor="admin-manual-config-product">{t('admin.manualConfigsProduct')}</Label>
              <select
                id="admin-manual-config-product"
                data-testid="admin-manual-config-product"
                className={SELECT_CLASS}
                value={addProduct}
                onChange={(event) => {
                  resetAddAttempt()
                  setAddProduct(event.target.value)
                }}
              >
                <option value="">-</option>
                {products.map((product) => (
                  <option key={product.code} value={product.code}>
                    {product.name || product.code}
                  </option>
                ))}
              </select>
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-manual-config-content">{t('admin.manualConfigsContent')}</Label>
              <Textarea
                id="admin-manual-config-content"
                data-testid="admin-manual-config-content"
                placeholder={t('admin.manualConfigsContentHint')}
                value={addText}
                onChange={(event) => {
                  resetAddAttempt()
                  setAddText(event.target.value)
                }}
              />
            </div>
            <Button
              data-testid="admin-manual-config-add"
              disabled={panelName === '' || add.isPending}
              onClick={submitAdd}
            >
              {t('admin.manualConfigsAdd')}
            </Button>
          </div>
        </>
      )}

      {editTarget ? (
        <Sheet
          open
          onClose={() => {
            if (!update.isPending) closeEdit()
          }}
          canClose={!update.isPending}
          title={t('admin.manualConfigsEdit')}
          footer={
            <div className="flex gap-2">
              <Button
                variant="outline"
                className="flex-1"
                onClick={closeEdit}
                disabled={update.isPending}
              >
                {t('admin.manualConfigsCancel')}
              </Button>
              <Button
                className="flex-1"
                data-testid="admin-manual-config-edit-save"
                onClick={submitEdit}
                disabled={update.isPending}
              >
                {t('admin.manualConfigsSave')}
              </Button>
            </div>
          }
        >
          <div className="space-y-3">
            <p className="text-[11px] text-muted-foreground">
              #{editTarget.item.id} · {editTarget.item.name}
            </p>
            <Textarea
              data-testid="admin-manual-config-edit-content"
              value={editText}
              onChange={(event) => setEditText(event.target.value)}
            />
            {editError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {editError}
              </p>
            ) : null}
          </div>
        </Sheet>
      ) : null}

      {deleteTarget ? (
        <ConfirmSheet
          title={t('admin.manualConfigsDeleteTitle')}
          description={
            confirmError || t('admin.manualConfigsDeleteDesc', { name: deleteTarget.item.name })
          }
          confirmLabel={t('admin.manualConfigsDelete')}
          pending={remove.isPending}
          destructive
          onConfirm={() =>
            remove.mutate({
              id: deleteTarget.item.id,
              serial: deleteTarget.serial,
              intent: JSON.stringify({ config_id: deleteTarget.item.id }),
            })
          }
          onClose={() => {
            setDeleteTarget(null)
            setConfirmError('')
          }}
        />
      ) : null}
    </section>
  )
}
