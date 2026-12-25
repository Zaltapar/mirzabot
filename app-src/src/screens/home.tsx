import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  ArrowUpRight,
  CalendarClock,
  ChevronRight,
  Copy,
  CreditCard,
  Download,
  Gift,
  Layers,
  LifeBuoy,
  Plus,
  Wallet,
} from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { toast } from 'sonner'

import { AdminEntry } from '../components/admin/admin-entry'
import { AgentEntry } from '../components/agent/agent-entry'
import { BrandMark } from '../components/brand/BrandMark'
import { EmptyServiceArt } from '../components/brand/EmptyServiceArt'
import { BrowserLogin } from '../components/layout/browser-login'
import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { ConnectSheet } from '../components/service/connect-sheet'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent } from '../components/ui/card'
import { ProgressRing } from '../components/ui/progress-ring'
import { Skeleton } from '../components/ui/skeleton'
import { StatusDot } from '../components/ui/status-dot'
import { EmptyState, ErrorState } from '../components/ui/state'
import { newIdempotencyKey } from '../lib/buying'
import { copyText } from '../lib/clipboard'
import { apiErrorMessage } from '../lib/error-message'
import { formatNumber, formatTraffic, localizeDigits } from '../lib/format'
import { useI18n } from '../lib/i18n'
import { daysLeftFromExpire } from '../lib/jalali'
import {
  queryKeys,
  serviceQueryOptions,
  useFeatureStatus,
  useImportOptions,
  useInvoicesInfinite,
  useService,
  useUserInfo,
} from '../lib/queries'
import { useSession } from '../lib/session'
import { createTestAccount } from '../lib/service-actions'
import { statusLabelKey } from '../lib/status'
import { readCachedSubscription, writeCachedSubscription } from '../lib/subscription-cache'
import { getUser, haptic } from '../lib/telegram'
import type { InvoiceSummary } from '../lib/types'

function isActive(invoice: InvoiceSummary): boolean {
  return invoice.status.trim().toLowerCase() === 'active'
}

export function HomeScreen() {
  const { t, lang } = useI18n()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const session = useSession()
  const ready = session.status === 'ready'
  // Browser guests may read the public catalog; the account blocks (wallet
  // chip, service card, trial) still require a session.
  const guest = session.mode === 'browser' && session.status === 'guest'

  const userInfo = useUserInfo(ready)
  const featureStatus = useFeatureStatus(ready || guest)
  const invoices = useInvoicesInfinite(ready, '')
  const importOptions = useImportOptions(ready)
  const rows = useMemo(
    () => (invoices.data?.pages ?? []).flatMap((page) => page.invoices ?? []),
    [invoices.data],
  )

  // Most relevant service: the first active one, else the newest listed.
  const primary = useMemo(() => rows.find(isActive) ?? rows[0], [rows])
  const serviceUsername = primary?.username ?? ''
  const service = useService(serviceUsername, ready && Boolean(primary))

  // Warm the detail screen as soon as the active service is known. This is the
  // same query key/queryFn the detail screen uses, so prefetchQuery dedupes
  // with the card's own query and its staleTime prevents repeat requests.
  useEffect(() => {
    if (!ready || !serviceUsername) return
    void queryClient.prefetchQuery(serviceQueryOptions(serviceUsername))
  }, [ready, serviceUsername, queryClient])

  // The invoice list is paginated: walk a bounded number of pages until an
  // active service is found, so home never shows an expired service while an
  // active one sits on page 2.
  const AUTO_ACTIVE_PAGES = 5
  const autoPages = useRef(0)
  const fetchNextPage = invoices.fetchNextPage
  useEffect(() => {
    if (!ready || invoices.isPending || invoices.isFetchingNextPage) return
    if (!invoices.hasNextPage || rows.some(isActive)) return
    if ((invoices.data?.pages.length ?? 0) >= AUTO_ACTIVE_PAGES) return
    if (autoPages.current >= AUTO_ACTIVE_PAGES) return
    autoPages.current += 1
    void fetchNextPage()
  }, [
    ready,
    invoices.isPending,
    invoices.isFetchingNextPage,
    invoices.hasNextPage,
    invoices.data,
    rows,
    fetchNextPage,
  ])

  const liveLink =
    (service.data?.service_output ?? []).find(
      (config) => config && config.type === 'link' && config.value,
    )?.value ?? ''
  const cached = primary ? readCachedSubscription(primary.username) : null
  // The saved link is a fallback for when the API cannot answer; a live
  // response without a link is authoritative and must not show stale data.
  const subLink = liveLink || (!service.data ? cached?.link ?? '' : '')
  const servicesTotal = invoices.data?.pages[0]?.meta?.totalItems ?? rows.length

  useEffect(() => {
    if (primary && liveLink) writeCachedSubscription(primary.username, liveLink)
  }, [primary, liveLink])

  const [connectOpen, setConnectOpen] = useState(false)
  const [trialKey] = useState(() => newIdempotencyKey())

  const trial = useMutation({
    mutationFn: () => createTestAccount(trialKey),
    onSuccess: (result) => {
      haptic.notification('success')
      toast.success(t('home.trialSuccess'))
      void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      void queryClient.invalidateQueries({ queryKey: queryKeys.featureStatus })
      if (result.username) navigate(`/services/${encodeURIComponent(result.username)}`)
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(apiErrorMessage(error, t))
    },
  })

  const telegramUser = getUser()
  const firstName = telegramUser?.first_name?.trim()
  const balance = userInfo.data ? Number(userInfo.data.balance) : null

  const primaryExpire =
    primary?.is_imported === true && service.data?.expiration_time
      ? service.data.expiration_time
      : (primary?.expire ?? '')
  const daysInfo = primary ? daysLeftFromExpire(primaryExpire) : null
  const expiryText = (() => {
    if (!primary) return ''
    if (!daysInfo) return localizeDigits(primaryExpire, lang)
    if (daysInfo.unlimited) return t('home.noExpiry')
    if (daysInfo.days > 0) {
      return t('home.daysLeft', { days: formatNumber(daysInfo.days, lang) })
    }
    if (daysInfo.days === 0) return t('home.expiresToday')
    return t('home.expiredAgo')
  })()

  const totalGb = service.data?.total_traffic_gb ?? 0
  const usedGb = service.data?.used_traffic_gb ?? 0
  const remainingGb = service.data?.remaining_traffic_gb ?? 0
  const importedService = service.data?.is_imported === true
  const importedCanRenew = importedService && service.data?.can_renew === true
  const showRenew = !importedService || importedCanRenew
  const trafficAvailable = importedService ? service.data?.traffic_available === true : true
  const unlimitedTraffic = trafficAvailable && totalGb <= 0
  const percent =
    trafficAvailable && !unlimitedTraffic && totalGb > 0 ? Math.min(100, Math.round((usedGb / totalGb) * 100)) : 0
  const primaryTitle = service.data?.display_name || primary?.display_name || service.data?.real_username || primary?.real_username || primary?.product_name || (primary?.is_imported ? t('service.importedService') : (primary?.username ?? ''))
  const renewLabel = service.data?.display_name || primary?.display_name || service.data?.real_username || primary?.real_username || ''
  const renewUrl = `/plans?renew=${encodeURIComponent(primary?.username ?? '')}${renewLabel ? `&renewLabel=${encodeURIComponent(renewLabel)}` : ''}`

  const copySubLink = async () => {
    if (!subLink) {
      haptic.notification('error')
      toast.error(t('home.copySubEmpty'))
      return
    }
    const ok = await copyText(subLink)
    if (ok) {
      haptic.notification('success')
      toast.success(t('home.copySubDone'))
    } else {
      haptic.notification('error')
      toast.error(t('service.copyFailed'))
    }
  }

  const trialAvailable = Boolean(
    featureStatus.data?.test_account_available && featureStatus.data?.usertest,
  )

  return (
    <Page
      title={firstName ? `${t('home.greeting')} ${firstName}` : t('home.title')}
      subtitle={t('home.subtitle')}
      action={<BrandMark size={40} />}
    >
      {guest ? (
        <BrowserLogin variant="cta" />
      ) : !ready ? (
        <SessionNotice rows={1} icon={CreditCard} />
      ) : (
        <>
          <div className="mb-3 flex items-center justify-between gap-2">
            <Link
              to="/wallet"
              onClick={() => haptic.selection()}
              className="inline-flex min-h-11 min-w-0 items-center gap-1.5 rounded-full border border-border bg-card px-3 py-1.5 text-xs font-medium shadow-sm transition-colors hover:bg-muted"
            >
              <Wallet className="size-3.5 shrink-0 text-brand" aria-hidden />
              {userInfo.isPending ? (
                <Skeleton className="h-4 w-16 rounded-full" />
              ) : userInfo.isError || balance === null ? (
                <span className="text-muted-foreground">{t('common.retry')}</span>
              ) : (
                <>
                  <span className="text-muted-foreground">{t('home.walletChip')}</span>
                  <span className="truncate tabular-nums">{formatNumber(balance, lang)}</span>
                  <span className="text-[10px] text-muted-foreground">{t('common.toman')}</span>
                </>
              )}
            </Link>
            <Link
              to="/services"
              onClick={() => haptic.selection()}
              className="inline-flex min-h-11 shrink-0 items-center gap-1 text-[11px] text-muted-foreground"
            >
              {t('home.servicesCount', { count: formatNumber(servicesTotal, lang) })}
              <ChevronRight className="size-3.5 rtl:rotate-180" aria-hidden />
            </Link>
          </div>

          {invoices.isPending ? (
            <Skeleton className="h-[198px] w-full rounded-2xl" />
          ) : invoices.isError ? (
            <ErrorState
              title={t('errors.title')}
              message={apiErrorMessage(invoices.error, t)}
              retryLabel={t('common.retry')}
              onRetry={() => void invoices.refetch()}
            />
          ) : primary ? (
            <Card className="relative">
              {/* Stretched link: the whole card opens the service detail, while
                  the Connect/Renew buttons below stay above it (z-10) and keep
                  their own actions. */}
              <Link
                to={`/services/${encodeURIComponent(primary.username)}`}
                onClick={() => haptic.selection()}
                aria-label={t('home.openService', { username: primary.username })}
                className="absolute inset-0 rounded-2xl focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
              />
              <CardContent className="pt-4">
                <div className="flex items-center justify-between gap-2">
                  <span className="flex items-center gap-2 text-xs font-medium text-muted-foreground">
                    <StatusDot status={primary.status} />
                    {isActive(primary)
                      ? t('home.activeService')
                      : t(statusLabelKey(primary.status))}
                  </span>
                  <Badge variant="muted">
                    {importedService
                      ? t('service.importedService')
                      : unlimitedTraffic
                        ? t('home.unlimited')
                        : t('home.percentUsed', {
                            percent: localizeDigits(String(percent), lang),
                          })}
                  </Badge>
                </div>

                <div className="mt-3 flex items-center gap-4">
                  <ProgressRing
                    className="pointer-events-none"
                    percent={unlimitedTraffic ? 100 : percent}
                    label={
                      <span className="text-sm font-bold tabular-nums">
                        {unlimitedTraffic ? '∞' : localizeDigits(`${percent}%`, lang)}
                      </span>
                    }
                  />
                  <div className="min-w-0 flex-1">
                    <bdi dir="ltr" className="block truncate font-mono text-base font-bold">
                      {primaryTitle}
                    </bdi>
                    <div className="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                      <span className="inline-flex items-center gap-1">
                        <CalendarClock className="size-3.5" aria-hidden />
                        {expiryText}
                      </span>
                    </div>
                    {service.isPending ? (
                      <Skeleton className="mt-2 h-4 w-32 rounded-md" />
                    ) : service.isError ? (
                      <p className="mt-2 text-[11px] text-muted-foreground">
                        {apiErrorMessage(service.error, t)}
                      </p>
                    ) : (
                      <p className="mt-2 truncate text-[11px] text-muted-foreground">
                        {!trafficAvailable
                          ? t('common.unknown')
                          : unlimitedTraffic
                            ? t('service.unlimitedTraffic')
                            : t('home.trafficOf', {
                                used: formatTraffic(usedGb, lang),
                                total: formatTraffic(totalGb, lang),
                              })}
                        {trafficAvailable && !unlimitedTraffic ? ` · ${t('service.remaining')}: ${formatTraffic(remainingGb, lang)}` : ''}
                      </p>
                    )}
                  </div>
                </div>

                <div className={`relative z-10 mt-4 grid gap-2 ${showRenew ? 'grid-cols-2' : 'grid-cols-1'}`}>
                  {showRenew ? (
                    <Button
                      onClick={() => {
                        haptic.selection()
                        navigate(renewUrl)
                      }}
                    >
                      <Plus className="size-4" aria-hidden />
                      {t('home.renew')}
                    </Button>
                  ) : null}
                  <Button
                    variant="secondary"
                    disabled={service.isPending && !subLink}
                    onClick={() => {
                      haptic.selection()
                      if (subLink) setConnectOpen(true)
                      else navigate(`/services/${encodeURIComponent(primary.username)}`)
                    }}
                  >
                    <ArrowUpRight className="size-4" aria-hidden />
                    {t('home.connect')}
                  </Button>
                </div>
              </CardContent>
            </Card>
          ) : (
            <EmptyState
              art={<EmptyServiceArt size={160} />}
              title={t('home.servicesEmpty')}
              description={t('services.emptyDesc')}
              action={
                trialAvailable ? (
                  <div className="space-y-2">
                    <Button
                      size="sm"
                      disabled={trial.isPending}
                      onClick={() => {
                        haptic.selection()
                        trial.mutate()
                      }}
                    >
                      <Gift className="size-4" aria-hidden />
                      {t('home.trial')}
                    </Button>
                    <p className="text-[10px] text-muted-foreground">{t('home.trialHint')}</p>
                  </div>
                ) : (
                  <Link
                    to="/plans"
                    className="inline-flex min-h-11 items-center rounded-xl bg-primary px-4 text-xs font-medium text-primary-foreground"
                  >
                    {t('home.quickPlans')}
                  </Link>
                )
              }
            />
          )}

          {/* Second attraction after the current service: the single, prominent
              entry point to buying a new plan (the quick actions must not
              repeat it). */}
          {primary ? (
            <Link
              to="/plans"
              onClick={() => haptic.selection()}
              className="mt-3 flex items-center gap-3 rounded-2xl bg-primary p-4 text-primary-foreground shadow-sm transition-opacity hover:opacity-95 active:opacity-90"
            >
              <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary-foreground/15">
                <Layers className="size-5" aria-hidden />
              </span>
              <span className="min-w-0 flex-1">
                <span className="block text-sm font-semibold">{t('home.buyPlan')}</span>
                <span className="block truncate text-[11px] opacity-80">
                  {t('home.buyPlanHint')}
                </span>
              </span>
              <ChevronRight className="size-4 shrink-0 opacity-80 rtl:rotate-180" aria-hidden />
            </Link>
          ) : null}

          <div className="mt-3 grid grid-cols-2 gap-2">
            <button
              type="button"
              disabled={service.isPending && !subLink}
              onClick={() => void copySubLink()}
              className="flex flex-col items-center gap-1.5 rounded-2xl border border-border bg-card p-3 text-[11px] font-medium shadow-sm transition-colors hover:bg-muted active:opacity-80 disabled:opacity-50"
            >
              <Copy className="size-4 text-brand" aria-hidden />
              {t('home.copySub')}
            </button>
            <Link
              to="/services"
              onClick={() => haptic.selection()}
              className="flex flex-col items-center gap-1.5 rounded-2xl border border-border bg-card p-3 text-[11px] font-medium shadow-sm transition-colors hover:bg-muted active:opacity-80"
            >
              <CreditCard className="size-4 text-brand" aria-hidden />
              {t('home.quickServices')}
            </Link>
            {importOptions.data?.enabled ? (
              <Link
                to="/import"
                data-testid="home-import-entry"
                onClick={() => haptic.selection()}
                className="flex flex-col items-center gap-1.5 rounded-2xl border border-border bg-card p-3 text-[11px] font-medium shadow-sm transition-colors hover:bg-muted active:opacity-80"
              >
                <Download className="size-4 text-brand" aria-hidden />
                {t('home.importSub')}
              </Link>
            ) : null}
            <Link
              to="/support"
              data-testid="home-support-entry"
              onClick={() => haptic.selection()}
              title={t('home.supportHint')}
              className="flex flex-col items-center gap-1.5 rounded-2xl border border-border bg-card p-3 text-[11px] font-medium shadow-sm transition-colors hover:bg-muted active:opacity-80"
            >
              <LifeBuoy className="size-4 text-brand" aria-hidden />
              {t('home.quickSupport')}
            </Link>
          </div>

          {userInfo.data?.is_agent === true ? <AgentEntry className="mt-3" /> : null}

          {userInfo.data?.is_admin === true ? <AdminEntry className="mt-3" /> : null}
        </>
      )}

      {connectOpen && subLink ? (
        <ConnectSheet
          username={primary?.username ?? ''}
          link={subLink}
          cached={!liveLink && !service.data && Boolean(cached)}
          onClose={() => setConnectOpen(false)}
        />
      ) : null}
    </Page>
  )
}
