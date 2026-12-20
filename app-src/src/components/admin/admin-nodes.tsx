import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Network } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import { adminNodeDelete, adminNodeReconnect, adminNodeUpdate } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminNodeDetail, useAdminNodes, useAdminPanels } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminNodeSummary } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/**
 * Nodes tab: Marzban panel picker, node list with status/coefficient badges
 * and a per-node editor for the allow-listed fields (name, address, usage
 * coefficient), plus reconnect and a keyed destructive delete ConfirmSheet.
 * Panel credential values are never read or rendered here.
 */
export function AdminNodes() {
  const { t } = useI18n()
  const queryClient = useQueryClient()

  const panels = useAdminPanels(true)
  const marzbanPanels = (panels.data?.items ?? []).filter((panel) => panel.type === 'marzban')
  const [selectedPanel, setSelectedPanel] = useState('')
  const panelName = marzbanPanels.some((panel) => panel.name === selectedPanel)
    ? selectedPanel
    : (marzbanPanels[0]?.name ?? '')

  const [nodeId, setNodeId] = useState(0)
  const [name, setName] = useState('')
  const [address, setAddress] = useState('')
  const [coefficient, setCoefficient] = useState('')
  const [actionError, setActionError] = useState('')
  const [deleteOpen, setDeleteOpen] = useState(false)
  const [deleteError, setDeleteError] = useState('')

  const nodes = useAdminNodes(panelName)
  const detail = useAdminNodeDetail(panelName, nodeId)
  const nodeRows = nodes.data?.nodes ?? []

  const deleteIntent = `${panelName}:${nodeId}`
  const coefficientValue = coefficient.trim() === '' ? Number.NaN : Number(coefficient)
  const usageCoefficient =
    Number.isFinite(coefficientValue) && coefficientValue >= 0 ? coefficientValue : undefined
  const inlineError = actionError || deleteError

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const clearErrors = () => {
    setActionError('')
    setDeleteError('')
  }

  const updateNode = useMutation({
    mutationFn: () => adminNodeUpdate(panelName, nodeId, { name, address, usageCoefficient }),
    onSuccess: () => {
      setActionError('')
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: (error) => {
      setActionError(apiErrorMessage(error, t))
      haptic.notification('error')
    },
  })

  const reconnectNode = useMutation({
    mutationFn: () => adminNodeReconnect(panelName, nodeId),
    onSuccess: () => {
      setActionError('')
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: (error) => {
      setActionError(apiErrorMessage(error, t))
      haptic.notification('error')
    },
  })

  const deleteNode = useMutation({
    mutationFn: () =>
      adminNodeDelete(
        panelName,
        nodeId,
        persistentIdempotencyKey('admin-node-delete', deleteIntent),
      ),
    onSuccess: () => {
      clearIdempotencyKey('admin-node-delete', deleteIntent)
      setDeleteOpen(false)
      clearErrors()
      setNodeId(0)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
    },
    onError: (error) => {
      setDeleteError(apiErrorMessage(error, t))
      haptic.notification('error')
    },
  })

  const openNode = (node: AdminNodeSummary) => {
    haptic.selection()
    clearErrors()
    setDeleteOpen(false)
    setNodeId(node.id)
    setName(node.name)
    setAddress(node.address)
    setCoefficient(String(node.usage_coefficient))
  }

  return (
    <section className="space-y-3" data-testid="admin-nodes">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Network className="size-4 text-brand" aria-hidden />
        {t('admin.nodesTitle')}
      </h2>
      <p className="text-xs text-muted-foreground">{t('admin.nodesDesc')}</p>

      {panels.isPending ? (
        <ListSkeleton rows={2} />
      ) : panels.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(panels.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void panels.refetch()}
        />
      ) : marzbanPanels.length === 0 ? (
        <div data-testid="admin-nodes-empty">
          <EmptyState icon={Network} title={t('admin.nodesNoPanels')} />
        </div>
      ) : (
        <>
          <div className="space-y-1">
            <Label htmlFor="admin-nodes-panel-select">{t('admin.nodesPanel')}</Label>
            <select
              id="admin-nodes-panel-select"
              className={SELECT_CLASS}
              data-testid="admin-nodes-panel"
              value={panelName}
              disabled={deleteNode.isPending}
              onChange={(event) => {
                setSelectedPanel(event.target.value)
                setNodeId(0)
                clearErrors()
              }}
            >
              {marzbanPanels.map((panel) => (
                <option key={panel.name} value={panel.name}>
                  {panel.name}
                </option>
              ))}
            </select>
          </div>

          {nodes.isPending ? (
            <ListSkeleton rows={3} />
          ) : nodes.isError ? (
            <ErrorState
              title={t('errors.title')}
              message={apiErrorMessage(nodes.error, t)}
              retryLabel={t('common.retry')}
              onRetry={() => void nodes.refetch()}
            />
          ) : nodeRows.length === 0 ? (
            <div data-testid="admin-nodes-empty">
              <EmptyState icon={Network} title={t('admin.nodesEmpty')} />
            </div>
          ) : (
            <div className="space-y-2">
              {nodeRows.map((node) => (
                <div
                  key={node.id}
                  data-testid="admin-node-row"
                  className="flex items-start justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
                >
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-semibold">{node.name || '—'}</p>
                    <p
                      dir="ltr"
                      className="mt-0.5 truncate text-start font-mono text-[11px] text-muted-foreground"
                    >
                      {node.address || '—'}
                    </p>
                    <div className="mt-1 flex flex-wrap items-center gap-1.5">
                      <Badge variant="muted">
                        {t('admin.nodeStatus')}: {node.status || '—'}
                      </Badge>
                      <Badge variant="muted">
                        {t('admin.nodeCoefficient')}: {node.usage_coefficient}
                      </Badge>
                    </div>
                  </div>
                  <Button
                    variant="outline"
                    size="sm"
                    className="shrink-0"
                    data-testid="admin-node-open"
                    disabled={deleteNode.isPending}
                    onClick={() => openNode(node)}
                  >
                    {t('admin.nodeManage')}
                  </Button>
                </div>
              ))}
            </div>
          )}

          {nodeId > 0 ? (
            detail.isPending ? (
              <ListSkeleton rows={3} />
            ) : detail.isError ? (
              <ErrorState
                title={t('errors.title')}
                message={apiErrorMessage(detail.error, t)}
                retryLabel={t('common.retry')}
                onRetry={() => void detail.refetch()}
              />
            ) : detail.data ? (
              <div
                data-testid="admin-node-detail"
                className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm"
              >
                <div className="flex flex-wrap items-center gap-2">
                  <Badge variant="muted">
                    {t('admin.nodeStatus')}: {detail.data.status || '—'}
                  </Badge>
                  <span className="text-[11px] text-muted-foreground">
                    {detail.data.usage_available
                      ? t('admin.nodeUsage', { total: detail.data.usage_total })
                      : t('admin.nodeUsageUnavailable')}
                  </span>
                </div>

                <div className="space-y-1">
                  <Label htmlFor="admin-node-name">{t('admin.nodeName')}</Label>
                  <Input
                    id="admin-node-name"
                    data-testid="admin-node-name"
                    value={name}
                    onChange={(event) => {
                      setName(event.target.value)
                      clearErrors()
                    }}
                  />
                </div>

                <div className="space-y-1">
                  <Label htmlFor="admin-node-address">{t('admin.nodeAddress')}</Label>
                  <Input
                    id="admin-node-address"
                    dir="ltr"
                    autoComplete="off"
                    data-testid="admin-node-address"
                    value={address}
                    onChange={(event) => {
                      setAddress(event.target.value)
                      clearErrors()
                    }}
                  />
                </div>

                <div className="space-y-1">
                  <Label htmlFor="admin-node-coefficient">{t('admin.nodeCoefficient')}</Label>
                  <Input
                    id="admin-node-coefficient"
                    type="number"
                    inputMode="decimal"
                    min="0"
                    step="0.1"
                    data-testid="admin-node-coefficient"
                    value={coefficient}
                    onChange={(event) => {
                      setCoefficient(event.target.value)
                      clearErrors()
                    }}
                  />
                </div>

                <div className="flex flex-wrap gap-2">
                  <Button
                    data-testid="admin-node-save"
                    disabled={
                      updateNode.isPending ||
                      name.trim() === '' ||
                      address.trim() === '' ||
                      usageCoefficient === undefined
                    }
                    onClick={() => updateNode.mutate()}
                  >
                    {updateNode.isPending ? t('common.loading') : t('admin.nodeSave')}
                  </Button>
                  <Button
                    variant="outline"
                    data-testid="admin-node-reconnect"
                    disabled={reconnectNode.isPending}
                    onClick={() => reconnectNode.mutate()}
                  >
                    {reconnectNode.isPending
                      ? t('common.loading')
                      : t('admin.nodeReconnect')}
                  </Button>
                  <Button
                    variant="destructive"
                    data-testid="admin-node-delete"
                    disabled={deleteNode.isPending}
                    onClick={() => {
                      clearErrors()
                      setDeleteOpen(true)
                    }}
                  >
                    {t('admin.nodeDelete')}
                  </Button>
                </div>

                {inlineError !== '' ? (
                  <p role="alert" data-testid="admin-node-error" className="text-sm text-red-600">
                    {inlineError}
                  </p>
                ) : null}
              </div>
            ) : null
          ) : null}
        </>
      )}

      {deleteOpen && nodeId > 0 ? (
        <ConfirmSheet
          title={t('admin.nodeDeleteTitle')}
          description={deleteError || t('admin.nodeDeleteDesc')}
          confirmLabel={t('admin.nodeDeleteConfirm')}
          pending={deleteNode.isPending}
          destructive
          onConfirm={() => deleteNode.mutate()}
          onClose={() => {
            if (deleteNode.isPending) return
            setDeleteOpen(false)
            setDeleteError('')
          }}
        />
      ) : null}
    </section>
  )
}
