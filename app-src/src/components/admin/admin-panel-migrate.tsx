import { useMutation } from '@tanstack/react-query'
import { ArrowRightLeft } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import {
  adminPanelMigrateBulkDryRun,
  adminPanelMigrateBulkRetry,
  adminPanelMigrateBulkRun,
  adminPanelMigrateSingle,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminPanelMigrateStatus } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type {
  AdminPanelMigrateBatch,
  AdminPanelMigrateDryRun,
  AdminPanelMigrateItem,
} from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

const IDEM_SCOPE = 'admin-panel-migrate'

/** Engine and dry-run reason vocabulary mapped to dictionary keys. */
const REASON_KEYS: Record<string, TranslationKey> = {
  incompatible_pair: 'admin.panelMigrateReason.incompatible_pair',
  manualsale_blocked: 'admin.panelMigrateReason.manualsale_blocked',
  unsupported_type: 'admin.panelMigrateReason.unsupported_type',
  target_no_inbounds: 'admin.panelMigrateReason.target_no_inbounds',
  target_disabled: 'admin.panelMigrateReason.target_disabled',
  source_unreadable: 'admin.panelMigrateReason.source_unreadable',
  duplicate_on_target: 'admin.panelMigrateReason.duplicate_on_target',
  on_hold_blocked: 'admin.panelMigrateReason.on_hold_blocked',
  status_blocked: 'admin.panelMigrateReason.status_blocked',
  same_server_requires_confirm: 'admin.panelMigrateReason.same_server_requires_confirm',
  in_progress: 'admin.panelMigrateReason.in_progress',
}

/** The engine reason carried in an API error's obj, when present. */
function migrateErrorReason(error: unknown): string {
  if (!(error instanceof ApiError)) return ''
  const payload = error.payload
  if (typeof payload !== 'object' || payload === null) return ''
  const obj = (payload as { obj?: unknown }).obj
  if (typeof obj !== 'object' || obj === null) return ''
  const reason = (obj as { reason?: unknown }).reason
  return typeof reason === 'string' ? reason : ''
}

function isMigrateDisabled(error: unknown): boolean {
  return error instanceof ApiError && error.message === 'migrate_disabled'
}

/**
 * System tab: panel migration. Reads the gate, panel picker and batch size from
 * the status hook; single, batch and retry are keyed destructive actions behind
 * a ConfirmSheet, and the dry run is read-only. Every result is rendered from
 * the frozen DTOs as plain text - no raw HTML and no credential value ever
 * reaches this screen.
 */
export function AdminPanelMigrate() {
  const { t } = useI18n()
  const status = useAdminPanelMigrateStatus()

  const [sourceCode, setSourceCode] = useState('')
  const [targetCode, setTargetCode] = useState('')
  const [rebuild, setRebuild] = useState(false)
  const [sameServer, setSameServer] = useState(false)
  const [invoiceId, setInvoiceId] = useState('')

  const [singleConfirm, setSingleConfirm] = useState(false)
  const [bulkConfirm, setBulkConfirm] = useState(false)
  const [retryConfirm, setRetryConfirm] = useState(false)

  const [singleResult, setSingleResult] = useState<AdminPanelMigrateItem | null>(null)
  const [dryRun, setDryRun] = useState<AdminPanelMigrateDryRun | null>(null)
  const [batch, setBatch] = useState<AdminPanelMigrateBatch | null>(null)

  const [singleError, setSingleError] = useState<unknown>(null)
  const [dryRunError, setDryRunError] = useState<unknown>(null)
  const [batchError, setBatchError] = useState<unknown>(null)

  const panels = status.data?.panels ?? []
  const source = panels.some((panel) => panel.code === sourceCode)
    ? sourceCode
    : (panels[0]?.code ?? '')
  const targets = panels.filter((panel) => panel.code !== source)
  const target = targets.some((panel) => panel.code === targetCode)
    ? targetCode
    : (targets[0]?.code ?? '')
  const locked = status.data?.enabled === false
  const id = invoiceId.trim()

  const clearErrors = () => {
    setSingleError(null)
    setDryRunError(null)
    setBatchError(null)
  }

  /** Shared failure side effects: haptic and a status refresh when the gate closed. */
  const noteError = (error: unknown) => {
    haptic.notification('error')
    if (isMigrateDisabled(error)) void status.refetch()
  }

  const reasonLabel = (reason: string): string => {
    const key = REASON_KEYS[reason]
    return key ? t(key) : t('admin.panelMigrateFailed')
  }

  const errorText = (error: unknown): string => {
    if (isMigrateDisabled(error)) return t('admin.panelMigrateDisabled')
    const reason = migrateErrorReason(error)
    const message = apiErrorMessage(error, t)
    return reason === '' ? message : message + ' · ' + reasonLabel(reason)
  }

  const renderError = (error: unknown) => {
    if (error === null) return null
    if (isMigrateDisabled(error)) {
      return (
        <div
          data-testid="admin-panel-migrate-disabled"
          className="rounded-xl border border-border bg-muted p-2 text-[11px] text-muted-foreground"
        >
          {t('admin.panelMigrateDisabled')}
        </div>
      )
    }
    return (
      <p role="alert" className="text-[11px] text-destructive">
        {errorText(error)}
      </p>
    )
  }

  const single = useMutation({
    mutationFn: (vars: { id: string; target: string }) =>
      adminPanelMigrateSingle(
        vars.id,
        vars.target,
        sameServer,
        persistentIdempotencyKey(IDEM_SCOPE, 'single:' + vars.id + ':' + vars.target),
      ),
    onSuccess: (result, vars) => {
      clearIdempotencyKey(IDEM_SCOPE, 'single:' + vars.id + ':' + vars.target)
      setSingleResult(result)
      setDryRun(null)
      setBatch(null)
      setSingleError(null)
      setSingleConfirm(false)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
    },
    onError: (error) => {
      setSingleError(error)
      noteError(error)
    },
  })

  const dryRunMutation = useMutation({
    mutationFn: () => adminPanelMigrateBulkDryRun(source, target, rebuild),
    onSuccess: (result) => {
      setDryRun(result)
      setSingleResult(null)
      setBatch(null)
      setDryRunError(null)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
    },
    onError: (error) => {
      setDryRunError(error)
      noteError(error)
    },
  })

  const bulkRun = useMutation({
    mutationFn: (vars: { batchId: string; cursor: string }) =>
      adminPanelMigrateBulkRun(
        source,
        target,
        {
          batchId: vars.batchId,
          nextCursor: vars.cursor,
          rebuildFromInvoice: rebuild,
          sameServerConfirmed: sameServer,
        },
        persistentIdempotencyKey(IDEM_SCOPE, 'batch:' + vars.batchId + ':' + vars.cursor),
      ),
    onSuccess: (result, vars) => {
      clearIdempotencyKey(IDEM_SCOPE, 'batch:' + vars.batchId + ':' + vars.cursor)
      setBatch(result)
      setSingleResult(null)
      setDryRun(null)
      setBatchError(null)
      setBulkConfirm(false)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
    },
    onError: (error) => {
      setBatchError(error)
      noteError(error)
    },
  })

  const retry = useMutation({
    mutationFn: (batchId: string) =>
      adminPanelMigrateBulkRetry(
        batchId,
        target,
        { rebuildFromInvoice: rebuild, sameServerConfirmed: sameServer },
        persistentIdempotencyKey(IDEM_SCOPE, 'retry:' + batchId),
      ),
    onSuccess: (result, batchId) => {
      clearIdempotencyKey(IDEM_SCOPE, 'retry:' + batchId)
      // The retry response carries next_cursor '', but the batch may still have
      // pages left: keep the cursor of the same batch so "next" stays available.
      setBatch((prev) =>
        prev !== null && prev.batch_id === result.batch_id && result.next_cursor === ''
          ? { ...result, next_cursor: prev.next_cursor }
          : result,
      )
      setBatchError(null)
      setRetryConfirm(false)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
    },
    onError: (error) => {
      setBatchError(error)
      noteError(error)
    },
  })

  const batchPending = bulkRun.isPending || retry.isPending

  const dryCounts: { key: TranslationKey; value: number }[] = dryRun
    ? [
        { key: 'admin.panelMigrateEligible', value: dryRun.eligible },
        { key: 'admin.panelMigrateBlockedIncompatible', value: dryRun.blocked_incompatible },
        { key: 'admin.panelMigrateBlockedStatus', value: dryRun.blocked_status },
        { key: 'admin.panelMigrateSourceUnreachable', value: dryRun.source_unreachable },
        { key: 'admin.panelMigrateDuplicateOnTarget', value: dryRun.duplicate_on_target },
      ]
    : []

  return (
    <section className="space-y-3" data-testid="admin-panel-migrate">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <ArrowRightLeft className="size-4 text-brand" aria-hidden />
        {t('admin.panelMigrateTitle')}
      </h2>
      <p className="text-xs text-muted-foreground">{t('admin.panelMigrateDesc')}</p>

      {status.isPending ? (
        <ListSkeleton rows={2} />
      ) : status.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(status.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void status.refetch()}
        />
      ) : status.data ? (
        <div className="space-y-3">
          <div data-testid="admin-panel-migrate-status" className="flex flex-wrap items-center gap-2">
            <Badge variant={locked ? 'muted' : 'success'}>
              {locked ? t('admin.panelMigrateDisabled') : t('admin.panelMigrateEnabled')}
            </Badge>
            <span className="text-[11px] text-muted-foreground">
              {t('admin.panelMigrateBatchSize')}: {status.data.batch_size}
            </span>
          </div>

          {locked ? (
            <div
              data-testid="admin-panel-migrate-disabled"
              className="rounded-xl border border-border bg-muted p-2 text-[11px] text-muted-foreground"
            >
              {t('admin.panelMigrateDisabled')}
            </div>
          ) : null}

          <div className="grid grid-cols-2 gap-2">
            <div className="space-y-1">
              <Label htmlFor="admin-panel-migrate-source">{t('admin.panelMigrateSource')}</Label>
              <select
                id="admin-panel-migrate-source"
                className={SELECT_CLASS}
                data-testid="admin-panel-migrate-source"
                value={source}
                disabled={locked || batchPending}
                onChange={(event) => {
                  setSourceCode(event.target.value)
                  setBatch(null)
                  clearErrors()
                }}
              >
                {panels.map((panel) => (
                  <option key={panel.code} value={panel.code}>
                    {panel.name} ({panel.type})
                  </option>
                ))}
              </select>
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-panel-migrate-target">{t('admin.panelMigrateTarget')}</Label>
              <select
                id="admin-panel-migrate-target"
                className={SELECT_CLASS}
                data-testid="admin-panel-migrate-target"
                value={target}
                disabled={locked || batchPending}
                onChange={(event) => {
                  setTargetCode(event.target.value)
                  setBatch(null)
                  clearErrors()
                }}
              >
                {targets.map((panel) => (
                  <option key={panel.code} value={panel.code}>
                    {panel.name} ({panel.type})
                  </option>
                ))}
              </select>
            </div>
          </div>

          <div className="flex flex-wrap gap-x-4 gap-y-1">
            <label className="flex items-center gap-1.5 text-xs">
              <input
                type="checkbox"
                checked={rebuild}
                disabled={locked || batchPending}
                onChange={(event) => {
                  setRebuild(event.target.checked)
                  clearErrors()
                }}
              />
              {t('admin.panelMigrateRebuild')}
            </label>
            <label className="flex items-center gap-1.5 text-xs">
              <input
                type="checkbox"
                checked={sameServer}
                disabled={locked || batchPending}
                onChange={(event) => {
                  setSameServer(event.target.checked)
                  clearErrors()
                }}
              />
              {t('admin.panelMigrateSameServer')}
            </label>
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3">
            <Label htmlFor="admin-panel-migrate-invoice">{t('admin.panelMigrateInvoice')}</Label>
            <Input
              id="admin-panel-migrate-invoice"
              data-testid="admin-panel-migrate-invoice"
              value={invoiceId}
              disabled={locked || single.isPending}
              onChange={(event) => {
                setInvoiceId(event.target.value)
                setSingleError(null)
              }}
            />
            <Button
              data-testid="admin-panel-migrate-single"
              variant="outline"
              disabled={locked || single.isPending || id === '' || target === ''}
              onClick={() => {
                haptic.selection()
                setSingleError(null)
                setSingleConfirm(true)
              }}
            >
              {t('admin.panelMigrateSingle')}
            </Button>
            {renderError(singleError)}
          </div>

          <div className="flex flex-wrap gap-2">
            <Button
              data-testid="admin-panel-migrate-dry-run"
              variant="outline"
              disabled={locked || dryRunMutation.isPending || source === '' || target === ''}
              onClick={() => {
                haptic.selection()
                dryRunMutation.mutate()
              }}
            >
              {t('admin.panelMigrateDryRun')}
            </Button>
            <Button
              data-testid="admin-panel-migrate-run"
              disabled={locked || batchPending || source === '' || target === ''}
              onClick={() => {
                haptic.selection()
                setBatchError(null)
                setBulkConfirm(true)
              }}
            >
              {t('admin.panelMigrateRun')}
            </Button>
          </div>
          {renderError(dryRunError)}

          {batch ? (
            <div className="space-y-2 rounded-2xl border border-border bg-card p-3">
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs font-medium">
                  {batch.done}/{batch.processed}
                </span>
                {batch.next_cursor !== '' ? (
                  <Button
                    data-testid="admin-panel-migrate-next"
                    size="sm"
                    variant="outline"
                    disabled={locked || batchPending}
                    onClick={() => bulkRun.mutate({ batchId: batch.batch_id, cursor: batch.next_cursor })}
                  >
                    {t('admin.panelMigrateNext')}
                  </Button>
                ) : null}
                {batch.failed > 0 ? (
                  <Button
                    data-testid="admin-panel-migrate-retry"
                    size="sm"
                    variant="destructive"
                    disabled={locked || batchPending}
                    onClick={() => {
                      haptic.selection()
                      setBatchError(null)
                      setRetryConfirm(true)
                    }}
                  >
                    {t('admin.panelMigrateRetry')}
                  </Button>
                ) : null}
              </div>
            </div>
          ) : null}
          {renderError(batchError)}

          <div data-testid="admin-panel-migrate-results" className="space-y-2">
            {singleResult ? (
              <div className="rounded-xl border border-border bg-card p-2 text-xs">
                <p className="font-medium">{singleResult.id_invoice}</p>
                <p className="text-muted-foreground">
                  {singleResult.ok
                    ? singleResult.phase
                    : reasonLabel(singleResult.reason)}
                </p>
              </div>
            ) : null}

            {dryRun ? (
              <div className="space-y-1 rounded-xl border border-border bg-card p-2 text-xs">
                {dryCounts.map((row) => (
                  <p key={row.key}>
                    {t(row.key)}: {row.value}
                  </p>
                ))}
                {dryRun.items.slice(0, 20).map((item) => (
                  <p key={item.id_invoice + ':' + item.reason} className="text-muted-foreground">
                    {item.id_invoice} ·{' '}
                    {item.reason === ''
                      ? t('admin.panelMigrateEligible')
                      : reasonLabel(item.reason)}
                  </p>
                ))}
              </div>
            ) : null}

            {batch ? (
              <ul className="space-y-1 rounded-xl border border-border bg-card p-2 text-xs">
                {batch.results.map((item, index) => (
                  <li
                    key={item.id_invoice + ':' + index}
                    className="flex items-start justify-between gap-2"
                  >
                    <span className="font-mono">{item.id_invoice}</span>
                    <span className={item.ok ? 'text-success-foreground' : 'text-destructive'}>
                      {item.ok ? item.phase : reasonLabel(item.reason)}
                    </span>
                  </li>
                ))}
              </ul>
            ) : null}

            {!singleResult && !dryRun && !batch ? (
              <p className="text-xs text-muted-foreground">{t('admin.panelMigrateResultsEmpty')}</p>
            ) : null}
          </div>
        </div>
      ) : null}

      {singleConfirm ? (
        <ConfirmSheet
          title={t('admin.panelMigrateSingle')}
          description={
            singleError !== null
              ? errorText(singleError)
              : t('admin.panelMigrateConfirmSingle', { id, panel: target })
          }
          confirmLabel={t('common.confirm')}
          pending={single.isPending}
          destructive
          onConfirm={() => single.mutate({ id, target })}
          onClose={() => {
            setSingleConfirm(false)
            setSingleError(null)
          }}
        />
      ) : null}

      {bulkConfirm ? (
        <ConfirmSheet
          title={t('admin.panelMigrateRun')}
          description={
            batchError !== null
              ? errorText(batchError)
              : t('admin.panelMigrateConfirmBulk', { from: source, to: target })
          }
          confirmLabel={t('common.confirm')}
          pending={bulkRun.isPending}
          destructive
          onConfirm={() => bulkRun.mutate({ batchId: '', cursor: '' })}
          onClose={() => {
            setBulkConfirm(false)
            setBatchError(null)
          }}
        />
      ) : null}

      {retryConfirm && batch ? (
        <ConfirmSheet
          title={t('admin.panelMigrateRetry')}
          description={
            batchError !== null
              ? errorText(batchError)
              : t('admin.panelMigrateRetry') + ' · ' + batch.batch_id
          }
          confirmLabel={t('common.confirm')}
          pending={retry.isPending}
          destructive
          onConfirm={() => retry.mutate(batch.batch_id)}
          onClose={() => {
            setRetryConfirm(false)
            setBatchError(null)
          }}
        />
      ) : null}
    </section>
  )
}
