import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  AlertTriangle,
  ArrowLeft,
  CalendarClock,
  ChevronRight,
  Copy,
  Eye,
  EyeOff,
  FileText,
  Gauge,
  Gift,
  KeyRound,
  Link2,
  MessageSquareWarning,
  Pencil,
  Power,
  RefreshCw,
  RotateCw,
  Trash2,
  Wallet,
  WifiOff,
} from 'lucide-react'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { toast } from 'sonner'

import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { AutoRenewCard } from '../components/service/auto-renew-card'
import { AutoRenewSheet } from '../components/service/auto-renew-sheet'
import { ConfirmSheet } from '../components/service/confirm-sheet'
import { ExtraPurchaseSheet } from '../components/service/extra-purchase-sheet'
import { NoteSheet } from '../components/service/note-sheet'
import { ReportSheet } from '../components/service/report-sheet'
import { SubscriptionBlock } from '../components/service/subscription-block'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '../components/ui/card'
import { Switch } from '../components/ui/switch'
import { ErrorState, ListSkeleton } from '../components/ui/state'
import { copyText } from '../lib/clipboard'
import { apiErrorMessage } from '../lib/error-message'
import { formatNumber, formatTraffic, localizeDigits } from '../lib/format'
import { useI18n, type TranslationKey } from '../lib/i18n'
import { clearIdempotencyKey } from '../lib/idempotency'
import { daysLeftFromExpire } from '../lib/jalali'
import { discountedPrice } from '../lib/pricing'
import { queryKeys, useExtraOptions, useFeatureStatus, useInvoices, useInvoicesInfinite, useService, useUserInfo } from '../lib/queries'
import { useSession } from '../lib/session'
import {
  autoRenewOffIntent,
  deleteExpiredService,
  deleteService,
  disableAutoRenew,
  editServiceNote,
  guardReportText,
  guardUsername,
  reportServiceIssue,
  rotateSubscriptionLink,
  toggleService,
} from '../lib/service-actions'
import { statusBadgeVariant, statusLabelKey } from '../lib/status'
import {
  clearCachedSubscription,
  readCachedSubscription,
  writeCachedSubscription,
} from '../lib/subscription-cache'
import { haptic } from '../lib/telegram'
import type { ServiceConfig, ServiceDetail } from '../lib/types'
import { useBackButton } from '../lib/use-telegram'

function finite(value: unknown, fallback = 0): number {
  const numeric = typeof value === 'number' ? value : Number(value)
  return Number.isFinite(numeric) ? numeric : fallback
}

function StatRow({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-border py-2 text-sm last:border-b-0">
      <dt className="shrink-0 text-muted-foreground">{label}</dt>
      <dd className="min-w-0 truncate text-end font-medium" dir="auto">
        {value}
      </dd>
    </div>
  )
}

function TrafficStat({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-xl bg-muted/60 px-2 py-2 text-center">
      <p className="text-[10px] text-muted-foreground">{label}</p>
      <p className="mt-0.5 truncate text-xs font-semibold tabular-nums">{value}</p>
    </div>
  )
}

const CONFIG_TYPE_KEYS: Record<ServiceConfig['type'], TranslationKey> = {
  link: 'service.typeLink',
  config: 'service.typeConfig',
  file: 'service.typeFile',
  password: 'service.typePassword',
}

const CONFIG_TYPE_ICONS = {
  link: Link2,
  config: FileText,
  file: FileText,
  password: KeyRound,
} as const

/**
 * Compact danger zone for a service whose detail could not be loaded (panel
 * row deleted or offline while only a cached copy exists). The invoice row is
 * still owned by the user, so deleting it must remain reachable even though
 * the success-branch card never renders. Owns its confirmation sheet.
 */
function UnavailableServiceCard({
  notice,
  onRetry,
  canDelete,
  activeCopy,
  pending,
  onDelete,
}: {
  notice: string
  onRetry: () => void
  canDelete: boolean
  activeCopy: boolean
  pending: boolean
  onDelete: () => void
}) {
  const { t } = useI18n()
  const [confirmOpen, setConfirmOpen] = useState(false)
  return (
    <Card>
      <CardContent className="space-y-3 pt-4">
        <div className="flex items-start gap-2 rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs leading-6 text-warning-foreground">
          <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
          <p>{notice}</p>
        </div>
        <div className="flex gap-2">
          <Button variant="outline" className="flex-1" onClick={onRetry}>
            <RefreshCw className="size-4" aria-hidden />
            {t('common.retry')}
          </Button>
          {canDelete ? (
            <Button
              variant="destructive"
              className="flex-1"
              onClick={() => {
                haptic.selection()
                setConfirmOpen(true)
              }}
            >
              <Trash2 className="size-4" aria-hidden />
              {t('service.delete')}
            </Button>
          ) : null}
        </div>
      </CardContent>
      {confirmOpen ? (
        <ConfirmSheet
          title={activeCopy ? t('service.deleteTitleActive') : t('service.deleteTitle')}
          description={
            activeCopy ? t('service.deleteWarningActive') : t('service.deleteWarning')
          }
          confirmLabel={
            activeCopy ? t('service.deleteConfirmActive') : t('service.deleteConfirm')
          }
          pending={pending}
          destructive
          onConfirm={onDelete}
          onClose={() => setConfirmOpen(false)}
        />
      ) : null}
    </Card>
  )
}

export function ServiceDetailScreen() {
  const { t, lang } = useI18n()
  const params = useParams()
  const username = guardUsername(params.username)
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const session = useSession()
  const ready = session.status === 'ready'

  const service = useService(username, ready)
  const features = useFeatureStatus(ready)
  const userInfo = useUserInfo(ready)
  const invoices = useInvoicesInfinite(ready, '')
  const extraOptions = useExtraOptions(username, ready && service.data !== undefined && service.data.is_imported !== true)

  const invoiceRow = useMemo(() => {
    if (!username) return undefined
    const rows = (invoices.data?.pages ?? []).flatMap((page) => page.invoices ?? [])
    const needle = username.toLowerCase()
    return rows.find((row) => String(row.username).toLowerCase() === needle)
  }, [invoices.data, username])

  // The list is paginated (max 10 per page), so a service opened directly may
  // not be on page 1. The invoices action supports a username search: only ask
  // for it when the cached list did not already contain the service.
  const directInvoice = useInvoices(
    ready && username.length > 0 && !invoices.isPending && !invoiceRow,
    1,
    username,
  )
  const invoice =
    invoiceRow ??
    directInvoice.data?.invoices.find(
      (row) => String(row.username).toLowerCase() === username.toLowerCase(),
    )

  const [cacheBust, setCacheBust] = useState(0)
  const cached = useMemo(() => readCachedSubscription(username), [username, cacheBust])

  const [noteOverride, setNoteOverride] = useState<string | null>(null)
  const [noteOpen, setNoteOpen] = useState(false)
  const [rotateOpen, setRotateOpen] = useState(false)
  const [deleteOpen, setDeleteOpen] = useState(false)
  const [reportOpen, setReportOpen] = useState(false)
  const [extraType, setExtraType] = useState<'volume' | 'time' | null>(null)
  const [autoRenewOpen, setAutoRenewOpen] = useState(false)
  const [revealedPasswords, setRevealedPasswords] = useState<Record<number, boolean>>({})

  const data: ServiceDetail | undefined = service.data
  const importedService = data?.is_imported === true
  const importedDisplayName = importedService ? ((data?.display_name ?? '').trim()) : ''
  const importedRealUsername = importedService ? ((data?.real_username ?? '').trim()) : ''
  const importedCanRenew = importedService && data?.can_renew === true
  const liveLink =
    (data?.service_output ?? []).find(
      (config) => config && config.type === 'link' && config.value,
    )?.value ?? ''
  // Cached links only fill the gap when the API has no answer at all.
  const subLink = liveLink || (!data ? cached?.link ?? '' : '')

  useEffect(() => {
    if (username && liveLink) writeCachedSubscription(username, liveLink)
  }, [username, liveLink])

  const goBack = useCallback(() => {
    if (window.history.length > 1) navigate(-1)
    else navigate('/services')
  }, [navigate])

  useBackButton(goBack)

  const panelStatus = String(data?.status ?? '').trim().toLowerCase()
  const invoiceStatus = String(invoice?.status ?? '').trim().toLowerCase()
  const normalizedStatus = panelStatus || invoiceStatus
  const statusLabel = normalizedStatus ? t(statusLabelKey(normalizedStatus)) : ''

  const totalGb = finite(data?.total_traffic_gb)
  const usedGb = finite(data?.used_traffic_gb)
  const remainingGb = finite(data?.remaining_traffic_gb)
  const trafficAvailable = importedService ? data?.traffic_available === true : true
  const unlimitedTraffic = trafficAvailable && totalGb <= 0
  const percent = unlimitedTraffic || !trafficAvailable ? 0 : Math.min(100, Math.round((usedGb / totalGb) * 100))
  const percentText = localizeDigits(String(percent), lang)

  const daysInfo = data ? daysLeftFromExpire(data.expiration_time) : null
  const expiryText = data
    ? localizeDigits(String(data.expiration_time || t('common.unknown')), lang)
    : ''

  const canToggle =
    !importedService &&
    (normalizedStatus === 'active' || normalizedStatus === 'disabled') &&
    features.data?.toggle_service !== false
  const checked = normalizedStatus === 'active'

  const allowNote = features.data?.edit_note !== false
  const allowRotate = !importedService && features.data?.change_link !== false
  const allowReport = features.data?.report_issue !== false
  const invoiceAllowsDelete = invoiceStatus === 'end_of_time' || invoiceStatus === 'end_of_volume'
  const panelAllowsDelete = ['expired', 'end_of_time', 'end_of_volume', 'limited'].includes(
    normalizedStatus,
  )
  // M1 mirror: every status except unpaid/removeby* is deletable (empty allowed).
  const allowlist = (status: string) => {
    const normalized = status.trim().toLowerCase()
    return normalized !== 'unpaid' && normalized !== 'removebyuser' && normalized !== 'removebyadmin'
  }
  // A waiting remove request blocks a second delete (the server answers 409).
  const pendingRemoveRequest = data?.pending_remove_request === true
  const canDelete =
    !pendingRemoveRequest &&
    ((features.data?.delete_service === true && allowlist(invoiceStatus || panelStatus)) ||
      (features.data?.delete_expired !== false && (invoice ? invoiceAllowsDelete : panelAllowsDelete)))
  const useDeleteService =
    features.data?.delete_service === true && allowlist(invoiceStatus || panelStatus)
  const expiredAllowsDelete = invoice ? invoiceAllowsDelete : panelAllowsDelete
  const useActiveDeleteCopy = useDeleteService && !expiredAllowsDelete

  // null means "no authoritative note right now" (invoice row gone and no local
  // edit): the last known value is kept so it does not look lost. An empty note
  // returned by the API or by a save is authoritative and clears the display.
  const authoritativeNote =
    noteOverride !== null ? noteOverride : invoice ? (invoice.note ?? '') : null
  const lastNoteRef = useRef('')
  useEffect(() => {
    if (authoritativeNote !== null) lastNoteRef.current = authoritativeNote
  }, [authoritativeNote])
  const displayedNote = authoritativeNote ?? lastNoteRef.current

  const showError = (error: unknown) => {
    haptic.notification('error')
    toast.error(apiErrorMessage(error, t))
  }

  const toggle = useMutation({
    mutationFn: (next: boolean) => toggleService(username, next),
    onSuccess: (result) => {
      haptic.notification('success')
      toast.success(t('service.toggleSuccess'))
      const nextStatus =
        typeof result?.status === 'string' ? result.status.trim().slice(0, 32) : ''
      if (nextStatus) {
        queryClient.setQueryData<ServiceDetail>(queryKeys.service(username), (old) =>
          old ? { ...old, status: nextStatus } : old,
        )
      } else {
        void service.refetch()
      }
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
    },
    onError: showError,
  })

  const noteMutation = useMutation({
    mutationFn: (value: string) => editServiceNote(username, value),
    onSuccess: (result) => {
      haptic.notification('success')
      toast.success(t('service.noteSaved'))
      setNoteOverride(typeof result?.note === 'string' ? result.note : '')
      setNoteOpen(false)
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
    },
    onError: showError,
  })

  const rotate = useMutation({
    mutationFn: () => rotateSubscriptionLink(username),
    onSuccess: (result) => {
      haptic.notification('success')
      toast.success(t('service.rotateSuccess'))
      const newLink = typeof result?.subscription_url === 'string' ? result.subscription_url.trim() : ''
      if (newLink) {
        writeCachedSubscription(username, newLink)
        queryClient.setQueryData<ServiceDetail>(queryKeys.service(username), (old) => {
          if (!old) return old
          const rest = old.service_output.filter((config) => config.type !== 'link')
          return { ...old, service_output: [{ type: 'link', value: newLink }, ...rest] }
        })
        setCacheBust((value) => value + 1)
      } else {
        void service.refetch()
      }
      setRotateOpen(false)
    },
    onError: (error) => {
      setRotateOpen(false)
      showError(error)
    },
  })

  const remove = useMutation({
    mutationFn: () => deleteExpiredService(username),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('service.deleteSuccess'))
      clearCachedSubscription(username)
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      navigate('/services', { replace: true })
    },
    onError: (error) => {
      setDeleteOpen(false)
      showError(error)
    },
  })

  // New-flag path: on error the sheet stays open so the same attempt (same
  // persistent idempotency intent inside deleteService) can be retried.
  const removeService = useMutation({
    mutationFn: () => deleteService(username, invoice?.id_invoice ?? data?.id_invoice),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('service.deleteSuccess'))
      clearCachedSubscription(username)
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      navigate('/services', { replace: true })
    },
    onError: showError,
  })

  // The fallback danger zone (error / offline-cached branches) keeps delete
  // reachable even when the service detail never loaded: same M2 gate, same
  // mutations and copy choice as the success-branch sheet.
  const fallbackDeleteReady = canDelete && Boolean(invoice?.id_invoice)
  const fallbackDeletePending = useDeleteService ? removeService.isPending : remove.isPending
  const fallbackDelete = () => (useDeleteService ? removeService.mutate() : remove.mutate())

  const autoRenewInvoiceId = invoice?.id_invoice ?? data?.id_invoice ?? ''

  const autoRenewOff = useMutation({
    mutationFn: () => disableAutoRenew(username, autoRenewInvoiceId),
    onSuccess: () => {
      // The server replays a stored key for 24h: forget it once delivered, or
      // the next off intent for this service would perform no write at all.
      clearIdempotencyKey('auto-renew-off', autoRenewOffIntent(username, autoRenewInvoiceId))
      haptic.notification('success')
      toast.success(t('service.autoRenewOffToast'))
      void queryClient.invalidateQueries({ queryKey: queryKeys.service(username) })
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
    },
    onError: showError,
  })

  const report = useMutation({
    mutationFn: (text: string) => {
      const context = [
        `Service: ${username}`,
        data?.product_name ? `Product: ${data.product_name}` : '',
      ]
        .filter(Boolean)
        .join('\n')
      const message = guardReportText(text)
      // Keep the whole payload inside the handler's 2000-char limit: the
      // service context is prepended, so the user text gets the rest.
      const budget = Math.max(0, 2000 - context.length - 2)
      return reportServiceIssue(username, `${context}\n\n${message.slice(0, budget)}`)
    },
    onSuccess: (result) => {
      haptic.notification('success')
      const ticket = typeof result?.ticket === 'string' ? result.ticket : ''
      toast.success(
        ticket
          ? `${t('service.reportSuccess')} · ${t('service.reportTicket', { ticket })}`
          : t('service.reportSuccess'),
      )
      setReportOpen(false)
    },
    onError: showError,
  })

  const copyValue = async (value: string) => {
    const ok = await copyText(value)
    if (ok) {
      haptic.notification('success')
      toast.success(t('common.copied'))
    } else {
      haptic.notification('error')
      toast.error(t('service.copyFailed'))
    }
  }

  const barTone =
    percent >= 90 ? 'bg-destructive' : percent >= 70 ? 'bg-warning' : 'bg-brand'

  const configs = (data?.service_output ?? []).filter(
    (config) => config && config.type !== 'link' && typeof config.value === 'string',
  )

  return (
    <Page
      title={t('service.title')}
      subtitle={data?.product_name || username || undefined}
      action={
        <Button variant="ghost" size="icon" aria-label={t('common.back')} onClick={goBack}>
          <ArrowLeft className="size-5 rtl:rotate-180" aria-hidden />
        </Button>
      }
    >
      {session.status !== 'ready' ? (
        <SessionNotice rows={3} icon={WifiOff} />
      ) : !username ? (
        <ErrorState title={t('service.notFound')} message={t('service.notFoundDesc')} />
      ) : service.isPending ? (
        <ListSkeleton
          rows={4}
          className="[&>*:nth-child(1)]:min-h-28 [&>*:nth-child(2)]:min-h-56 [&>*:nth-child(3)]:min-h-32 [&>*:nth-child(4)]:min-h-28"
        />
      ) : service.isError && !cached ? (
        <div className="space-y-3">
          <ErrorState
            title={t('service.notFound')}
            message={apiErrorMessage(service.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void service.refetch()}
          />
          {fallbackDeleteReady ? (
            <UnavailableServiceCard
              notice={apiErrorMessage(service.error, t)}
              onRetry={() => void service.refetch()}
              canDelete={canDelete}
              activeCopy={useActiveDeleteCopy}
              pending={fallbackDeletePending}
              onDelete={fallbackDelete}
            />
          ) : null}
        </div>
      ) : !data ? (
        <div className="space-y-3">
          <Card>
            <CardContent className="space-y-3 pt-4">
              <div className="flex items-start gap-2 rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs leading-6 text-warning-foreground">
                <WifiOff className="mt-0.5 size-4 shrink-0" aria-hidden />
                <p>{t('service.offlineNotice')}</p>
              </div>
              <bdi dir="ltr" className="block truncate font-mono text-sm font-semibold">
                {username}
              </bdi>
              <SubscriptionBlock link={subLink} cached showQr />
              <Button variant="outline" className="w-full" onClick={() => void service.refetch()}>
                <RefreshCw className="size-4" aria-hidden />
                {t('common.retry')}
              </Button>
            </CardContent>
          </Card>
          {fallbackDeleteReady ? (
            <UnavailableServiceCard
              notice={t('service.offlineNotice')}
              onRetry={() => void service.refetch()}
              canDelete={canDelete}
              activeCopy={useActiveDeleteCopy}
              pending={fallbackDeletePending}
              onDelete={fallbackDelete}
            />
          ) : null}
        </div>
      ) : (
        <div className="space-y-3">
          <Card>
            <CardContent className="pt-4">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="truncate text-sm font-semibold">
                    {importedService
                      ? (importedDisplayName || importedRealUsername || data.product_name || t('service.importedService'))
                      : (data.product_name || t('service.title'))}
                  </p>
                  <bdi
                    dir="ltr"
                    className="mt-0.5 block truncate font-mono text-xs text-muted-foreground"
                  >
                    {(() => {
                      if (!importedService) return data.username || username
                      const title = importedDisplayName || importedRealUsername || data.product_name || t('service.importedService')
                      if (importedRealUsername && importedRealUsername !== title) return importedRealUsername
                      if (data.product_name && data.product_name !== title) return data.product_name
                      return importedRealUsername || t('service.importedService')
                    })()}
                  </bdi>
                </div>
                <Badge variant={statusBadgeVariant(normalizedStatus)} className="shrink-0">
                  {statusLabel || t('status.unknown')}
                </Badge>
              </div>

              <div className="mt-3 flex items-center justify-between gap-3 rounded-xl bg-muted/50 px-3 py-2">
                <div className="min-w-0">
                  <p className="flex items-center gap-1.5 text-xs font-medium">
                    <Power className="size-3.5 text-brand" aria-hidden />
                    {t('service.toggle')}
                  </p>
                  <p className="mt-0.5 text-[10px] leading-4 text-muted-foreground">
                    {canToggle ? t('service.toggleHint') : t('service.toggleBlocked')}
                  </p>
                </div>
                <Switch
                  checked={checked}
                  onCheckedChange={(next) => {
                    haptic.selection()
                    toggle.mutate(next)
                  }}
                  disabled={!canToggle}
                  pending={toggle.isPending}
                  label={t('service.toggle')}
                />
              </div>

              {normalizedStatus === 'disabled' ? (
                <p className="mt-2 flex items-center gap-1.5 text-[11px] text-muted-foreground">
                  <WifiOff className="size-3.5" aria-hidden />
                  {t('service.disabledNotice')}
                </p>
              ) : null}
            </CardContent>
          </Card>

          <Card>
            <CardHeader className="flex-row items-center justify-between gap-2">
              <CardTitle className="flex items-center gap-2 text-sm">
                <Gauge className="size-4 text-brand" aria-hidden />
                {t('service.usage')}
              </CardTitle>
              <span className="text-[11px] font-medium text-muted-foreground">
                {!trafficAvailable
                  ? t('common.unknown')
                  : unlimitedTraffic
                    ? t('service.unlimitedTraffic')
                    : t('service.percentUsed', { percent: percentText })}
              </span>
            </CardHeader>
            <CardContent>
              <div
                className="h-2.5 overflow-hidden rounded-full bg-muted"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={percent}
                aria-label={t('service.usage')}
              >
                <div
                  className={`h-full rounded-full transition-[width] ${barTone}`}
                  style={{ width: `${unlimitedTraffic ? 100 : percent}%` }}
                />
              </div>

              <div className="mt-3 grid grid-cols-3 gap-2">
                <TrafficStat label={t('service.used')} value={!trafficAvailable ? t('common.unknown') : formatTraffic(usedGb, lang)} />
                <TrafficStat
                  label={t('service.remaining')}
                  value={!trafficAvailable ? t('common.unknown') : (unlimitedTraffic ? '∞' : formatTraffic(remainingGb, lang))}
                />
                <TrafficStat
                  label={t('service.total')}
                  value={!trafficAvailable ? t('common.unknown') : (unlimitedTraffic ? '∞' : formatTraffic(totalGb, lang))}
                />
              </div>

              <dl className="mt-3">
                <StatRow label={t('service.expire')} value={expiryText} />
                {daysInfo && !daysInfo.unlimited ? (
                  <StatRow
                    label={t('service.daysLeft')}
                    value={
                      daysInfo.days > 0
                        ? t('home.daysLeft', { days: formatNumber(daysInfo.days, lang) })
                        : daysInfo.days === 0
                          ? t('home.expiresToday')
                          : t('home.expiredAgo')
                    }
                  />
                ) : null}
                <StatRow
                  label={t('service.online')}
                  value={localizeDigits(String(data.online_at || t('common.unknown')), lang)}
                />
                <StatRow
                  label={t('service.lastUpdate')}
                  value={
                    data.last_subscription_update
                      ? localizeDigits(String(data.last_subscription_update), lang)
                      : '—'
                  }
                />
              </dl>
            </CardContent>
          </Card>

          {!importedService && extraOptions.data &&
          (extraOptions.data.volume.enabled || extraOptions.data.time.enabled) ? (
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-sm">
                  <Wallet className="size-4 text-brand" aria-hidden />
                  {t('service.extraTitle')}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-2">
                {extraOptions.data.volume.enabled ? (
                  <button
                    type="button"
                    onClick={() => {
                      haptic.selection()
                      setExtraType('volume')
                    }}
                    className="flex w-full items-center justify-between gap-2 rounded-xl border border-border bg-background p-3 text-sm transition-colors hover:bg-muted"
                  >
                    <span className="flex min-w-0 items-center gap-2">
                      <Gauge className="size-4 shrink-0 text-brand" aria-hidden />
                      <span className="truncate">{t('service.extraVolume')}</span>
                    </span>
                    <span className="flex shrink-0 items-center gap-1 text-[11px] text-muted-foreground">
                      <span className="hidden sm:inline" dir="auto">
                        {t('service.extraUnitHint', {
                          price: formatNumber(
                            discountedPrice(
                              extraOptions.data.volume.unit_price,
                              extraOptions.data.sale,
                            ),
                            lang,
                          ),
                          unit: t('service.extraVolumeUnit'),
                        })}
                      </span>
                      <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
                    </span>
                  </button>
                ) : null}
                {extraOptions.data.time.enabled ? (
                  <button
                    type="button"
                    onClick={() => {
                      haptic.selection()
                      setExtraType('time')
                    }}
                    className="flex w-full items-center justify-between gap-2 rounded-xl border border-border bg-background p-3 text-sm transition-colors hover:bg-muted"
                  >
                    <span className="flex min-w-0 items-center gap-2">
                      <CalendarClock className="size-4 shrink-0 text-brand" aria-hidden />
                      <span className="truncate">{t('service.extraTime')}</span>
                    </span>
                    <span className="flex shrink-0 items-center gap-1 text-[11px] text-muted-foreground">
                      <span className="hidden sm:inline" dir="auto">
                        {t('service.extraUnitHint', {
                          price: formatNumber(
                            discountedPrice(
                              extraOptions.data.time.unit_price,
                              extraOptions.data.sale,
                            ),
                            lang,
                          ),
                          unit: t('service.extraTimeUnitOne'),
                        })}
                      </span>
                      <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
                    </span>
                  </button>
                ) : null}
              </CardContent>
            </Card>
          ) : null}

          {!importedService && extraOptions.isError && !extraOptions.data ? (
            <Card>
              <CardContent className="flex items-center justify-between gap-3 pt-4">
                <span className="flex min-w-0 items-center gap-2 text-[11px] leading-5 text-muted-foreground">
                  <AlertTriangle className="size-4 shrink-0 text-warning" aria-hidden />
                  <span className="min-w-0">{apiErrorMessage(extraOptions.error, t)}</span>
                </span>
                <Button
                  variant="outline"
                  size="sm"
                  className="shrink-0"
                  onClick={() => void extraOptions.refetch()}
                  disabled={extraOptions.isFetching}
                >
                  {t('common.retry')}
                </Button>
              </CardContent>
            </Card>
          ) : null}

          <Card>
            <CardHeader className="flex-row items-center justify-between gap-2">
              <CardTitle className="flex items-center gap-2 text-sm">
                <Link2 className="size-4 text-brand" aria-hidden />
                {t('service.subscription')}
              </CardTitle>
              {allowRotate ? (
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => {
                    haptic.selection()
                    setRotateOpen(true)
                  }}
                >
                  <RotateCw className="size-3.5" aria-hidden />
                  {t('service.rotate')}
                </Button>
              ) : null}
            </CardHeader>
            <CardContent>
              <SubscriptionBlock link={subLink} cached={!liveLink && !data && Boolean(cached)} />
            </CardContent>
          </Card>

          {!importedService && (data.auto_renew?.enabled || (data.auto_renew?.flag && data.auto_renew?.eligible)) ? (
            <AutoRenewCard
              state={data.auto_renew}
              balance={Number(userInfo.data?.balance ?? 0) || 0}
              offPending={autoRenewOff.isPending}
              onEnable={() => setAutoRenewOpen(true)}
              onEdit={() => setAutoRenewOpen(true)}
              onDisable={() => autoRenewOff.mutate()}
            />
          ) : null}

          {configs.length > 0 ? (
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-sm">
                  <FileText className="size-4 text-brand" aria-hidden />
                  {t('service.configs')}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-2">
                {configs.map((config, index) => {
                  const Icon = CONFIG_TYPE_ICONS[config.type] ?? FileText
                  const isPassword = config.type === 'password'
                  const revealed = revealedPasswords[index] ?? false
                  const display =
                    isPassword && !revealed
                      ? '•'.repeat(Math.min(16, config.value.length || 8))
                      : config.value
                  return (
                    <div
                      key={`${config.type}-${index}`}
                      className="rounded-xl border border-border bg-background p-2"
                    >
                      <div className="flex items-center gap-1.5 text-[10px] font-medium uppercase tracking-wide text-muted-foreground">
                        <Icon className="size-3" aria-hidden />
                        {t(CONFIG_TYPE_KEYS[config.type] ?? 'service.typeConfig')}
                        {config.filename ? (
                          <bdi dir="ltr" className="ms-1 truncate normal-case tracking-normal">
                            {config.filename}
                          </bdi>
                        ) : null}
                      </div>
                      <div className="mt-1 flex items-center gap-2">
                        <bdi
                          dir="ltr"
                          title={isPassword && !revealed ? undefined : config.value}
                          className="min-w-0 flex-1 break-all font-mono text-[11px] leading-5"
                        >
                          {display}
                        </bdi>
                        {isPassword ? (
                          <Button
                            variant="ghost"
                            size="icon"
                            className="shrink-0"
                            aria-label={revealed ? t('common.close') : t('service.typePassword')}
                            onClick={() =>
                              setRevealedPasswords((current) => ({
                                ...current,
                                [index]: !revealed,
                              }))
                            }
                          >
                            {revealed ? (
                              <EyeOff className="size-4" aria-hidden />
                            ) : (
                              <Eye className="size-4" aria-hidden />
                            )}
                          </Button>
                        ) : null}
                        <Button
                          variant="ghost"
                          size="icon"
                          className="shrink-0"
                          aria-label={t('common.copy')}
                          onClick={() => void copyValue(config.value)}
                        >
                          <Copy className="size-4" aria-hidden />
                        </Button>
                      </div>
                    </div>
                  )
                })}
              </CardContent>
            </Card>
          ) : null}

          <Card>
            <CardHeader className="flex-row items-center justify-between gap-2">
              <CardTitle className="flex items-center gap-2 text-sm">
                <Pencil className="size-4 text-brand" aria-hidden />
                {t('service.note')}
              </CardTitle>
              {allowNote ? (
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => {
                    haptic.selection()
                    setNoteOpen(true)
                  }}
                >
                  {t('common.change')}
                </Button>
              ) : null}
            </CardHeader>
            <CardContent>
              <p className="text-xs leading-6 text-muted-foreground">
                {displayedNote || t('service.noteEmpty')}
              </p>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle className="text-sm">{t('service.dangerZone')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-2">
              {importedService && !importedCanRenew ? (
                <p className="rounded-xl border border-border bg-muted/40 p-3 text-xs text-muted-foreground">
                  {t('service.importedNoRenew')}
                </p>
              ) : (
                <Link
                  to={`/plans?renew=${encodeURIComponent(username)}${(() => {
                    const label = importedDisplayName || importedRealUsername || ''
                    return label ? `&renewLabel=${encodeURIComponent(label)}` : ''
                  })()}`}
                  onClick={() => haptic.selection()}
                  className="flex w-full items-center justify-between gap-2 rounded-xl border border-border bg-background p-3 text-sm transition-colors hover:bg-muted"
                >
                  <span className="flex items-center gap-2">
                    <Gift className="size-4 text-brand" aria-hidden />
                    {t('service.renew')}
                  </span>
                  <ChevronRight className="size-4 text-muted-foreground rtl:rotate-180" aria-hidden />
                </Link>
              )}

              {allowReport ? (
                <button
                  type="button"
                  onClick={() => {
                    haptic.selection()
                    setReportOpen(true)
                  }}
                  className="flex w-full items-center justify-between gap-2 rounded-xl border border-border bg-background p-3 text-sm transition-colors hover:bg-muted"
                >
                  <span className="flex items-center gap-2">
                    <MessageSquareWarning className="size-4 text-warning" aria-hidden />
                    {t('service.report')}
                  </span>
                  <ChevronRight className="size-4 text-muted-foreground rtl:rotate-180" aria-hidden />
                </button>
              ) : null}

              {pendingRemoveRequest ? (
                <p className="flex items-start gap-2 rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs leading-6 text-warning-foreground">
                  <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                  {t('service.pendingRequestNotice')}
                </p>
              ) : canDelete ? (
                <button
                  type="button"
                  onClick={() => {
                    haptic.selection()
                    setDeleteOpen(true)
                  }}
                  className="flex w-full items-center justify-between gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive transition-colors hover:bg-destructive/10"
                >
                  <span className="flex items-center gap-2">
                    <Trash2 className="size-4" aria-hidden />
                    {t('service.delete')}
                  </span>
                  <ChevronRight className="size-4 opacity-70 rtl:rotate-180" aria-hidden />
                </button>
              ) : null}
            </CardContent>
          </Card>
        </div>
      )}

      {extraType && extraOptions.data ? (
        <ExtraPurchaseSheet
          username={username}
          type={extraType}
          options={extraOptions.data}
          onClose={() => setExtraType(null)}
          onPurchased={(result) => {
            queryClient.setQueryData<ServiceDetail>(queryKeys.service(username), (old) =>
              old ? { ...old, ...result.service } : old,
            )
            // The summary can fall back to the pre-purchase snapshot if the
            // panel refresh failed: refetch so the screen never shows stale data.
            void queryClient.invalidateQueries({ queryKey: queryKeys.service(username) })
            setExtraType(null)
          }}
        />
      ) : null}

      {noteOpen ? (
        <NoteSheet
          initialNote={displayedNote}
          pending={noteMutation.isPending}
          onClose={() => setNoteOpen(false)}
          onSave={(value) => noteMutation.mutate(value)}
        />
      ) : null}

      {rotateOpen ? (
        <ConfirmSheet
          title={t('service.rotateTitle')}
          description={t('service.rotateWarning')}
          confirmLabel={t('service.rotateConfirm')}
          pending={rotate.isPending}
          destructive
          onConfirm={() => rotate.mutate()}
          onClose={() => setRotateOpen(false)}
        />
      ) : null}

      {deleteOpen ? (
        <ConfirmSheet
          title={useActiveDeleteCopy ? t('service.deleteTitleActive') : t('service.deleteTitle')}
          description={
            useActiveDeleteCopy ? t('service.deleteWarningActive') : t('service.deleteWarning')
          }
          confirmLabel={
            useActiveDeleteCopy ? t('service.deleteConfirmActive') : t('service.deleteConfirm')
          }
          pending={useDeleteService ? removeService.isPending : remove.isPending}
          destructive
          onConfirm={() => (useDeleteService ? removeService.mutate() : remove.mutate())}
          onClose={() => setDeleteOpen(false)}
        />
      ) : null}

      {reportOpen ? (
        <ReportSheet
          username={username}
          productName={data?.product_name ?? ''}
          pending={report.isPending}
          onClose={() => setReportOpen(false)}
          onSubmit={(text) => report.mutate(text)}
        />
      ) : null}

      {autoRenewOpen && data ? (
        <AutoRenewSheet
          open
          username={username}
          idInvoice={invoice?.id_invoice ?? data.id_invoice}
          panelId={data.panel_id}
          initial={data.auto_renew}
          onClose={() => setAutoRenewOpen(false)}
          onSaved={(state) => {
            haptic.notification('success')
            toast.success(t('service.autoRenewOnToast'))
            queryClient.setQueryData<ServiceDetail>(queryKeys.service(username), (old) =>
              old ? { ...old, auto_renew: state } : old,
            )
            // §B.5: the DTO is only an optimistic echo; the server row is
            // authoritative, so refetch the service after every set.
            void queryClient.invalidateQueries({ queryKey: queryKeys.service(username) })
            void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
          }}
        />
      ) : null}
    </Page>
  )
}
