import {
  ArrowLeft,
  CalendarClock,
  Copy,
  Gauge,
  Globe2,
  QrCode,
  Wifi,
} from 'lucide-react'
import { QRCodeSVG } from 'qrcode.react'
import { useCallback } from 'react'
import { useNavigate, useParams } from 'react-router'
import { toast } from 'sonner'

import { Page } from '../components/layout/page'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '../components/ui/card'
import { ErrorState, ListSkeleton } from '../components/ui/state'
import { apiErrorMessage } from '../lib/error-message'
import { formatTraffic } from '../lib/format'
import { useI18n } from '../lib/i18n'
import { useService } from '../lib/queries'
import { useSession } from '../lib/session'
import { statusBadgeVariant, statusLabelKey } from '../lib/status'
import { haptic } from '../lib/telegram'
import { useBackButton } from '../lib/use-telegram'

function StatRow({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-border py-2 text-sm last:border-b-0">
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="min-w-0 truncate font-medium" dir="auto">
        {value}
      </dd>
    </div>
  )
}

export function ServiceDetailScreen() {
  const { t, lang } = useI18n()
  const { username = '' } = useParams()
  const navigate = useNavigate()
  const session = useSession()
  const service = useService(username, session.status === 'ready')

  const goBack = useCallback(() => {
    if (window.history.length > 1) navigate(-1)
    else navigate('/services')
  }, [navigate])

  useBackButton(goBack)

  const copyText = useCallback(
    async (value: string) => {
      try {
        await navigator.clipboard.writeText(value)
        toast.success(t('common.copied'))
        haptic.notification('success')
      } catch {
        toast.error(t('errors.unknown'))
      }
    },
    [t],
  )

  const data = service.data
  const firstLink = data?.service_output.find(
    (config) => config.type === 'link' || config.type === 'config',
  )

  return (
    <Page
      title={t('service.title')}
      subtitle={username || undefined}
      action={
        <Button variant="ghost" size="icon" aria-label={t('common.back')} onClick={goBack}>
          <ArrowLeft className="size-5 rtl:rotate-180" aria-hidden />
        </Button>
      }
    >
      {session.status !== 'ready' ? (
        <ErrorState title={t('auth.openInTelegram')} message={t('auth.openInTelegramDesc')} />
      ) : service.isPending ? (
        <ListSkeleton rows={3} />
      ) : service.isError ? (
        <ErrorState
          title={t('service.notFound')}
          message={apiErrorMessage(service.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void service.refetch()}
        />
      ) : data ? (
        <div className="space-y-3">
          <Card>
            <CardHeader className="flex-row items-center justify-between gap-2">
              <div className="min-w-0">
                <CardTitle className="truncate font-mono" dir="ltr">
                  {data.username}
                </CardTitle>
                <p className="truncate text-xs text-muted-foreground">{data.product_name}</p>
              </div>
              <Badge variant={statusBadgeVariant(data.status)}>
                {t(statusLabelKey(data.status))}
              </Badge>
            </CardHeader>
            <CardContent>
              <div className="flex items-center justify-between text-xs text-muted-foreground">
                <span>{t('service.traffic')}</span>
                <span className="tabular-nums">
                  {formatTraffic(data.used_traffic_gb, lang)} / {formatTraffic(data.total_traffic_gb, lang)}
                </span>
              </div>
              <div
                className="mt-2 h-2 overflow-hidden rounded-full bg-muted"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={
                  data.total_traffic_gb > 0
                    ? Math.min(100, Math.round((data.used_traffic_gb / data.total_traffic_gb) * 100))
                    : 0
                }
              >
                <div
                  className="h-full rounded-full bg-primary transition-[width]"
                  style={{
                    width: `${
                      data.total_traffic_gb > 0
                        ? Math.min(100, Math.round((data.used_traffic_gb / data.total_traffic_gb) * 100))
                        : 0
                    }%`,
                  }}
                />
              </div>
              <p className="mt-2 text-xs text-muted-foreground">
                {t('service.remaining')}:{' '}
                <span className="font-medium text-foreground">
                  {formatTraffic(data.remaining_traffic_gb, lang)}
                </span>
              </p>
            </CardContent>
          </Card>

          <Card>
            <CardContent className="pt-4">
              <dl>
                <StatRow label={t('service.expire')} value={data.expiration_time} />
                <StatRow label={t('service.status')} value={t(statusLabelKey(data.status))} />
                <StatRow label={t('service.lastUpdate')} value={data.last_subscription_update ?? '—'} />
                <StatRow label={t('service.online')} value={data.online_at} />
              </dl>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <Globe2 className="size-4 text-primary" aria-hidden />
                {t('service.configs')}
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-2">
              {data.service_output.length === 0 ? (
                <p className="text-xs text-muted-foreground">{t('service.noConfigs')}</p>
              ) : (
                data.service_output.map((config, index) => (
                  <div
                    key={`${config.type}-${index}`}
                    className="flex items-center gap-2 rounded-xl border border-border bg-background p-2"
                  >
                    <div className="min-w-0 flex-1">
                      <p className="text-[10px] uppercase tracking-wide text-muted-foreground">
                        {config.type}
                      </p>
                      <p className="truncate font-mono text-xs" dir="ltr">
                        {config.value || '—'}
                      </p>
                    </div>
                    {config.value ? (
                      <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('common.copy')}
                        onClick={() => void copyText(config.value)}
                      >
                        <Copy className="size-4" aria-hidden />
                      </Button>
                    ) : null}
                  </div>
                ))
              )}
            </CardContent>
          </Card>

          {firstLink?.value ? (
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2">
                  <QrCode className="size-4 text-primary" aria-hidden />
                  {t('service.qr')}
                </CardTitle>
              </CardHeader>
              <CardContent className="flex justify-center">
                <QRCodeSVG
                  value={firstLink.value}
                  size={168}
                  level="M"
                  bgColor="#ffffff"
                  fgColor="#0b1220"
                  marginSize={2}
                />
              </CardContent>
            </Card>
          ) : null}

          <div className="grid grid-cols-3 gap-2 text-center text-[11px] text-muted-foreground">
            <div className="rounded-xl border border-border bg-card p-2">
              <Gauge className="mx-auto mb-1 size-4" aria-hidden />
              {formatTraffic(data.used_traffic_gb, lang)}
            </div>
            <div className="rounded-xl border border-border bg-card p-2">
              <CalendarClock className="mx-auto mb-1 size-4" aria-hidden />
              {data.expiration_time}
            </div>
            <div className="rounded-xl border border-border bg-card p-2">
              <Wifi className="mx-auto mb-1 size-4" aria-hidden />
              {data.online_at}
            </div>
          </div>
        </div>
      ) : null}
    </Page>
  )
}
