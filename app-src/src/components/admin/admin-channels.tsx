import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Megaphone, Plus, Radio, Trash2 } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminChannelCreate,
  adminChannelDelete,
  adminReportChannelSet,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TFunction } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminChannels } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminChannel } from '../../lib/types'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

/**
 * One stored idempotency key per delete attempt, scoped to
 * `admin-channel-delete`. Channels have no id, so the intent carries the
 * exact link. A new confirmation sheet bumps the serial; retrying the
 * still-open sheet reuses the key and a successful delete clears it.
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
    const key = persistentIdempotencyKey('admin-channel-delete', intentKey)
    keysRef.current.set(cacheId, key)
    return key
  }
  const clearAttempt = (serial: number, intent: string): void => {
    keysRef.current.delete(`${serial}|${intent}`)
    clearIdempotencyKey('admin-channel-delete', JSON.stringify({ serial, intent }))
  }
  return { beginAttempt, attemptKey, clearAttempt }
}

interface ChannelDeleteConfirm {
  channel: AdminChannel
  serial: number
  intent: string
}

function channelErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'channel_exists') return t('admin.channelExists')
    if (error.message === 'already_deleted') return t('admin.alreadyDeleted')
  }
  return apiErrorMessage(error, t)
}

function reportChannelErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError && error.message === 'report_channel_failed') {
    return t('admin.reportChannelFailed')
  }
  return apiErrorMessage(error, t)
}

/**
 * Content tab channels section: forced-join channel list, inline create
 * form, keyed destructive delete ConfirmSheet and the report channel setting
 * (with inline 502 `report_channel_failed` feedback).
 */
export function AdminChannels() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [link, setLink] = useState('')
  const [remark, setRemark] = useState('')
  const [linkjoin, setLinkjoin] = useState('')
  const [createError, setCreateError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<ChannelDeleteConfirm | null>(null)
  const [deleteError, setDeleteError] = useState('')
  const [reportInput, setReportInput] = useState('')
  const [reportError, setReportError] = useState('')

  const channels = useAdminChannels(true)
  const rows = channels.data?.items ?? []
  const currentReportChannel = channels.data?.report_channel ?? ''

  useEffect(() => {
    setReportInput(currentReportChannel)
  }, [currentReportChannel])

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const createChannel = useMutation({
    mutationFn: (v: { link: string; remark: string; linkjoin: string }) =>
      adminChannelCreate(v),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setLink('')
      setRemark('')
      setLinkjoin('')
      setCreateError('')
    },
    onError: (error) => {
      const message = channelErrorText(error, t)
      setCreateError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const deleteChannel = useMutation({
    mutationFn: (v: { link: string; serial: number; intent: string }) =>
      adminChannelDelete(v.link, keys.attemptKey(v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
      setDeleteError('')
    },
    onError: (error) => {
      const message = channelErrorText(error, t)
      setDeleteError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const saveReportChannel = useMutation({
    mutationFn: (channelId: string) => adminReportChannelSet(channelId),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setReportError('')
      invalidateAdmin()
    },
    onError: (error) => {
      const message = reportChannelErrorText(error, t)
      setReportError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const createValid =
    link.trim().length > 0 && remark.trim().length > 0 && linkjoin.trim().length > 0

  const submitChannel = () => {
    if (!createValid) return
    setCreateError('')
    createChannel.mutate({
      link: link.trim(),
      remark: remark.trim(),
      linkjoin: linkjoin.trim(),
    })
  }

  const openDelete = (item: AdminChannel) => {
    haptic.selection()
    setDeleteError('')
    setDeleteConfirm({
      channel: item,
      serial: keys.beginAttempt(),
      intent: JSON.stringify({ link: item.link }),
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-channels">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Radio className="size-4 text-brand" aria-hidden />
        {t('admin.channelsTitle')}
      </h2>

      {channels.isPending ? (
        <ListSkeleton rows={3} />
      ) : channels.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(channels.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void channels.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={Radio}
          title={t('admin.channelsEmpty')}
          description={t('admin.channelsEmptyDesc')}
        />
      ) : (
        <ul className="space-y-2">
          {rows.map((item) => (
            <li
              key={item.link}
              data-testid="admin-channel-row"
              className="flex items-start justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
            >
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-semibold">{item.remark || '—'}</p>
                <p
                  dir="ltr"
                  className="mt-0.5 truncate text-start font-mono text-[11px] text-muted-foreground"
                >
                  {item.link || '—'}
                </p>
                <p
                  dir="ltr"
                  className="mt-0.5 truncate text-start font-mono text-[11px] text-muted-foreground"
                >
                  {item.linkjoin || '—'}
                </p>
              </div>
              <Button
                variant="outline"
                size="sm"
                className="shrink-0 text-destructive"
                disabled={deleteChannel.isPending}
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
        <h3 className="text-xs font-semibold">{t('admin.createChannel')}</h3>
        <div className="space-y-1">
          <Label htmlFor="admin-channel-link">{t('admin.channelLink')}</Label>
          <Input
            id="admin-channel-link"
            dir="ltr"
            autoComplete="off"
            value={link}
            onChange={(event) => {
              setLink(event.target.value)
              setCreateError('')
            }}
          />
          {!link.trim() ? (
            <p className="text-[11px] text-destructive">{t('admin.channelLinkRequired')}</p>
          ) : null}
        </div>
        <div className="space-y-1">
          <Label htmlFor="admin-channel-remark">{t('admin.channelRemark')}</Label>
          <Input
            id="admin-channel-remark"
            autoComplete="off"
            value={remark}
            onChange={(event) => {
              setRemark(event.target.value)
              setCreateError('')
            }}
          />
          {!remark.trim() ? (
            <p className="text-[11px] text-destructive">{t('admin.channelRemarkRequired')}</p>
          ) : null}
        </div>
        <div className="space-y-1">
          <Label htmlFor="admin-channel-linkjoin">{t('admin.channelLinkjoin')}</Label>
          <Input
            id="admin-channel-linkjoin"
            dir="ltr"
            autoComplete="off"
            value={linkjoin}
            onChange={(event) => {
              setLinkjoin(event.target.value)
              setCreateError('')
            }}
          />
          {!linkjoin.trim() ? (
            <p className="text-[11px] text-destructive">
              {t('admin.channelLinkjoinRequired')}
            </p>
          ) : null}
        </div>
        {createError ? (
          <p role="alert" className="text-[11px] text-destructive">
            {createError}
          </p>
        ) : null}
        <Button
          size="sm"
          data-testid="admin-channel-create"
          disabled={!createValid || createChannel.isPending}
          onClick={submitChannel}
        >
          <Plus className="size-4" aria-hidden />
          {createChannel.isPending ? t('common.loading') : t('admin.createChannel')}
        </Button>
      </div>

      <div
        className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm"
        data-testid="admin-report-channel"
      >
        <h3 className="flex items-center gap-1.5 text-xs font-semibold">
          <Megaphone className="size-4 text-brand" aria-hidden />
          {t('admin.reportChannelTitle')}
        </h3>
        <p className="text-[11px] text-muted-foreground">
          {t('admin.reportChannelCurrent')}:{' '}
          <bdi dir="ltr" className="font-mono">
            {currentReportChannel || '—'}
          </bdi>
        </p>
        <div className="space-y-1">
          <Label htmlFor="admin-report-channel-id">{t('admin.reportChannelId')}</Label>
          <Input
            id="admin-report-channel-id"
            dir="ltr"
            inputMode="numeric"
            autoComplete="off"
            value={reportInput}
            onChange={(event) => {
              setReportInput(event.target.value)
              setReportError('')
            }}
          />
        </div>
        {reportError ? (
          <p role="alert" className="text-[11px] text-destructive">
            {reportError}
          </p>
        ) : null}
        <Button
          size="sm"
          disabled={saveReportChannel.isPending}
          onClick={() => {
            setReportError('')
            saveReportChannel.mutate(reportInput.trim())
          }}
        >
          {saveReportChannel.isPending ? t('common.loading') : t('admin.saveReportChannel')}
        </Button>
      </div>

      {deleteConfirm ? (
        <ConfirmSheet
          title={t('admin.deleteChannel')}
          description={
            deleteError ||
            t('admin.deleteChannelDesc', {
              remark: deleteConfirm.channel.remark || deleteConfirm.channel.link,
            })
          }
          confirmLabel={t('common.delete')}
          pending={deleteChannel.isPending}
          destructive
          onConfirm={() =>
            deleteChannel.mutate({
              link: deleteConfirm.channel.link,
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
