import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Inbox } from 'lucide-react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import { adminImportDecide } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber } from '../../lib/format'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminImportRequests } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

/**
 * One stored idempotency key per decision attempt, scoped to
 * `admin-import-decide`. A new confirmation sheet bumps the serial; retrying
 * the still-open sheet reuses the key and a successful decision clears it.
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
    const key = persistentIdempotencyKey('admin-import-decide', intentKey)
    keysRef.current.set(cacheId, key)
    return key
  }
  const clearAttempt = (serial: number, intent: string): void => {
    keysRef.current.delete(`${serial}|${intent}`)
    clearIdempotencyKey('admin-import-decide', JSON.stringify({ serial, intent }))
  }
  return { beginAttempt, attemptKey, clearAttempt }
}

type ImportDecision = 'approve' | 'deny'

interface ImportConfirm {
  id: number
  decision: ImportDecision
  serial: number
  intent: string
}

function importErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'conflict') return t('admin.importConflict')
    if (error.message === 'not_found') return t('admin.importGone')
  }
  return apiErrorMessage(error, t)
}

/**
 * Users tab: pending subscription import requests with per-row approve/deny
 * ConfirmSheets. The sub identity is shown as plain text on purpose: a
 * subscription URL is a bearer-like secret and must never become a link.
 */
export function AdminImports() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [confirm, setConfirm] = useState<ImportConfirm | null>(null)
  const [confirmError, setConfirmError] = useState('')

  const imports = useAdminImportRequests(true)
  const rows = imports.data?.items ?? []

  const decide = useMutation({
    mutationFn: (v: ImportConfirm) =>
      adminImportDecide(v.id, v.decision, keys.attemptKey(v.serial, v.intent)),
    onSuccess: (data, v) => {
      keys.clearAttempt(v.serial, v.intent)
      haptic.notification('success')
      toast.success(
        data.status === 'approved'
          ? t('admin.importApproved')
          : v.decision === 'approve'
            ? t('admin.importAutoDenied')
            : t('admin.importDenied'),
      )
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      setConfirm(null)
      setConfirmError('')
    },
    onError: (error) => {
      const message = importErrorText(error, t)
      setConfirmError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const openDecision = (id: number, decision: ImportDecision) => {
    haptic.selection()
    setConfirmError('')
    setConfirm({
      id,
      decision,
      serial: keys.beginAttempt(),
      intent: JSON.stringify({ id, decision }),
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-imports">
      <div>
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Inbox className="size-4 text-brand" aria-hidden />
          {t('admin.importsTitle')}
          {imports.data ? (
            <span className="rounded-full bg-muted px-2 py-0.5 text-[10px] font-normal text-muted-foreground">
              {formatNumber(imports.data.count, lang)}
            </span>
          ) : null}
        </h2>
        <p className="text-[11px] text-muted-foreground">{t('admin.importsDesc')}</p>
      </div>

      {imports.isPending ? (
        <ListSkeleton rows={3} />
      ) : imports.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(imports.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void imports.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState icon={Inbox} title={t('admin.importEmpty')} />
      ) : (
        <ul className="space-y-2">
          {rows.map((item) => (
            <li
              key={item.id}
              data-testid="admin-import-row"
              className="rounded-2xl border border-border bg-card p-3 shadow-sm"
            >
              <p className="min-w-0 truncate text-sm font-semibold">
                #{item.id} · {item.username}
              </p>
              <p className="mt-0.5 text-[11px] text-muted-foreground">
                {item.panel_name || '—'}
              </p>
              <p
                dir="ltr"
                className="mt-0.5 break-all text-start font-mono text-[11px] text-muted-foreground"
              >
                {item.sub_username || item.sub_url || '—'}
              </p>
              <div className="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-muted-foreground">
                <span>{t('admin.importTraffic', { traffic: item.remaining_traffic || '—' })}</span>
                <span>{t('admin.importDays', { days: item.remaining_days || '—' })}</span>
                <span>{item.created_at > 0 ? formatUnixDate(item.created_at, lang) : '—'}</span>
              </div>
              <div className="mt-2 flex flex-wrap gap-2">
                <Button
                  size="sm"
                  data-testid="admin-import-approve"
                  disabled={decide.isPending}
                  onClick={() => openDecision(item.id, 'approve')}
                >
                  {t('admin.importApprove')}
                </Button>
                <Button
                  size="sm"
                  variant="outline"
                  className="text-destructive"
                  data-testid="admin-import-deny"
                  disabled={decide.isPending}
                  onClick={() => openDecision(item.id, 'deny')}
                >
                  {t('admin.importDeny')}
                </Button>
              </div>
            </li>
          ))}
        </ul>
      )}

      {confirm ? (
        <ConfirmSheet
          title={
            confirm.decision === 'approve' ? t('admin.importApproveTitle') : t('admin.importDenyTitle')
          }
          description={
            confirmError ||
            t(confirm.decision === 'approve' ? 'admin.importApproveDesc' : 'admin.importDenyDesc', {
              id: confirm.id,
            })
          }
          confirmLabel={
            confirm.decision === 'approve' ? t('admin.importApprove') : t('admin.importDeny')
          }
          pending={decide.isPending}
          destructive={confirm.decision === 'deny'}
          onConfirm={() => decide.mutate(confirm)}
          onClose={() => {
            setConfirm(null)
            setConfirmError('')
          }}
        />
      ) : null}
    </section>
  )
}
