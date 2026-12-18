import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Building2, Plus, Trash2 } from 'lucide-react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import { adminDepartmentCreate, adminDepartmentDelete } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminDepartments } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminDepartment } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

const SLOT_DELETE = 'department-delete'

/**
 * One stored idempotency key per delete attempt. `beginAttempt(slot)` bumps
 * the slot serial whenever a new confirmation sheet opens (a new distinct
 * attempt); `attemptKey(slot, serial, intent)` caches the key minted by
 * persistentIdempotencyKey for that exact serial+payload intent in a ref, so
 * retrying the still-open sheet reuses the one stored key while a reopened
 * sheet mints a fresh one. Keys are generated inside lib/idempotency;
 * components never mint keys directly. `clearAttempt` forgets the stored key
 * after success so the same payload can be attempted again as a distinct
 * attempt.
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

interface DepartmentDeleteConfirm {
  department: AdminDepartment
  serial: number
  intent: string
}

function departmentErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'department_exists') return t('admin.departmentExists')
    if (error.message === 'not_found' || error.message === 'already_deleted') {
      return t('admin.departmentNotFound')
    }
  }
  return apiErrorMessage(error, t)
}

/**
 * Support departments section: list of departments (name + support id) with
 * an inline create form and a keyed destructive delete ConfirmSheet. Create
 * errors stay inline; delete errors stay in the open sheet so the admin sees
 * why the deletion was refused.
 */
export function AdminDepartments() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [supportId, setSupportId] = useState('')
  const [name, setName] = useState('')
  const [createError, setCreateError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<DepartmentDeleteConfirm | null>(null)
  const [deleteError, setDeleteError] = useState('')

  const departments = useAdminDepartments(true)
  const rows = departments.data?.items ?? []

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const create = useMutation({
    mutationFn: (v: { idsupport: string; name: string }) =>
      adminDepartmentCreate(v.idsupport, v.name),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setSupportId('')
      setName('')
      setCreateError('')
    },
    onError: (error) => {
      const message = departmentErrorText(error, t)
      setCreateError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const remove = useMutation({
    mutationFn: (v: { id: number; serial: number; intent: string }) =>
      adminDepartmentDelete(v.id, keys.attemptKey(SLOT_DELETE, v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(SLOT_DELETE, v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
      setDeleteError('')
    },
    onError: (error) => {
      const message = departmentErrorText(error, t)
      setDeleteError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const supportValid = /^\d+$/.test(supportId.trim())
  const createValid = supportValid && name.trim().length > 0

  const submitDepartment = () => {
    if (!createValid) return
    setCreateError('')
    create.mutate({ idsupport: supportId.trim(), name: name.trim() })
  }

  const openDelete = (department: AdminDepartment) => {
    haptic.selection()
    setDeleteError('')
    setDeleteConfirm({
      department,
      serial: keys.beginAttempt(SLOT_DELETE),
      intent: JSON.stringify({ id: department.id }),
    })
  }

  return (
    <section data-testid="admin-departments" className="space-y-4">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Building2 className="size-4 text-brand" aria-hidden />
        {t('admin.departmentsTitle')}
      </h2>

      {departments.isPending ? (
        <ListSkeleton rows={3} />
      ) : departments.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(departments.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void departments.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState icon={Building2} title={t('admin.departmentsEmpty')} />
      ) : (
        <ul className="space-y-2">
          {rows.map((item) => (
            <li
              key={item.id}
              data-testid="admin-department-row"
              className="flex items-center justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
            >
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-semibold">{item.name || '—'}</p>
                <p className="mt-0.5 flex items-center gap-1 text-[11px] text-muted-foreground">
                  <span>{t('admin.departmentSupportId')}:</span>
                  <bdi dir="ltr" className="font-mono">
                    {item.idsupport || '—'}
                  </bdi>
                </p>
              </div>
              <Button
                variant="outline"
                size="sm"
                className="shrink-0 text-destructive"
                data-testid={`admin-department-delete-${item.id}`}
                disabled={remove.isPending}
                onClick={() => openDelete(item)}
              >
                <Trash2 className="size-3.5" aria-hidden />
                {t('common.delete')}
              </Button>
            </li>
          ))}
        </ul>
      )}

      <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
        <h3 className="text-xs font-semibold">{t('admin.departmentCreate')}</h3>
        <div className="space-y-1">
          <Label htmlFor="admin-department-support">{t('admin.departmentSupportId')}</Label>
          <Input
            id="admin-department-support"
            dir="ltr"
            inputMode="numeric"
            autoComplete="off"
            value={supportId}
            onChange={(event) => {
              setSupportId(event.target.value)
              setCreateError('')
            }}
          />
          {supportId.trim() !== '' && !supportValid ? (
            <p className="text-[11px] text-destructive">
              {t('admin.departmentSupportIdInvalid')}
            </p>
          ) : null}
        </div>
        <div className="space-y-1">
          <Label htmlFor="admin-department-name">{t('admin.departmentName')}</Label>
          <Input
            id="admin-department-name"
            autoComplete="off"
            value={name}
            onChange={(event) => {
              setName(event.target.value)
              setCreateError('')
            }}
          />
          {!name.trim() ? (
            <p className="text-[11px] text-destructive">{t('admin.departmentNameRequired')}</p>
          ) : null}
        </div>
        {createError ? (
          <p role="alert" className="text-[11px] text-destructive">
            {createError}
          </p>
        ) : null}
        <Button
          size="sm"
          data-testid="admin-department-create"
          disabled={!createValid || create.isPending}
          onClick={submitDepartment}
        >
          <Plus className="size-4" aria-hidden />
          {create.isPending ? t('common.loading') : t('admin.departmentCreate')}
        </Button>
      </div>

      {deleteConfirm ? (
        <ConfirmSheet
          title={t('admin.departmentDeleteTitle')}
          description={
            deleteError ||
            t('admin.departmentDeleteDesc', { name: deleteConfirm.department.name })
          }
          confirmLabel={t('admin.departmentDelete')}
          pending={remove.isPending}
          destructive
          onConfirm={() =>
            remove.mutate({
              id: deleteConfirm.department.id,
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
