import { BarChart3, Bot, Gauge, ShieldCheck } from 'lucide-react'

import { agentPeriodKey } from '../../lib/agent'
import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { useAgentOverview, useAgentStats } from '../../lib/queries'
import type { AgentStatsDay } from '../../lib/types'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Card, CardContent } from '../ui/card'
import { Skeleton } from '../ui/skeleton'
import { ErrorState } from '../ui/state'
import { AgentInfoRow, AgentSection, AgentStatTile } from './shared'

/** Last-14-days order/turnover bars; heights are relative to the busiest day. */
function SalesSeries({ series }: { series: AgentStatsDay[] }) {
  const { t, lang } = useI18n()
  const max = Math.max(1, ...series.map((day) => day.amount))
  const first = series[0]?.date ?? ''
  const last = series[series.length - 1]?.date ?? ''
  return (
    <div className="mt-3">
      <div className="flex h-24 items-end gap-1" role="img" aria-label={t('agent.seriesAria')}>
        {series.map((day) => {
          const ratio = day.amount / max
          return (
            <div
              key={day.date}
              title={`${day.date} · ${day.orders} · ${day.amount}`}
              className="flex-1 rounded-t bg-primary/70"
              style={{ height: `${Math.max(day.amount > 0 ? 8 : 2, Math.round(ratio * 100))}%` }}
            />
          )
        })}
      </div>
      <div className="mt-1 flex items-center justify-between gap-2 text-[10px] text-muted-foreground">
        <span dir="ltr">{first.slice(5)}</span>
        <span>{t('agent.seriesHint')}</span>
        <span dir="ltr">{last.slice(5)}</span>
      </div>
      <p className="mt-1 text-[10px] text-muted-foreground">
        {t('agent.seriesTitle')} · {formatNumber(series.length, lang)}
      </p>
    </div>
  )
}

function OverviewSkeleton() {
  return (
    <div className="space-y-3" aria-busy="true">
      <Skeleton className="h-44 w-full rounded-2xl" />
      <Skeleton className="h-36 w-full rounded-2xl" />
      <Skeleton className="h-28 w-full rounded-2xl" />
    </div>
  )
}

export function AgentOverviewTab() {
  const { t, lang } = useI18n()
  const overview = useAgentOverview(true)
  const stats = useAgentStats(true)

  if (overview.isPending) return <OverviewSkeleton />
  if (overview.isError || !overview.data) {
    return (
      <ErrorState
        title={t('errors.title')}
        message={apiErrorMessage(overview.error, t)}
        retryLabel={t('common.retry')}
        onRetry={() => void overview.refetch()}
      />
    )
  }

  const data = overview.data
  const limits = data.sale_limits ?? {
    min: 0,
    max: 0,
    period: 'none',
    cap: 0,
    current: 0,
    remaining: null,
  }
  const bot = data.botsaz ?? {
    username: '',
    exists: false,
    webhook_configured: false,
    time: 0,
  }
  const roleLabel = data.agent === 'n2' ? t('agent.roleAdvanced') : t('agent.roleAgent')
  const expiry = data.expire > 0 ? formatUnixDate(data.expire, lang) : t('agent.noExpire')
  const botBadge = !bot.exists
    ? { variant: 'destructive' as const, label: t('agent.botMissing') }
    : !bot.webhook_configured
      ? { variant: 'warning' as const, label: t('agent.botNoWebhook') }
      : { variant: 'success' as const, label: t('agent.botHealthy') }
  const deposits = stats.data?.deposits ?? {
    confirmed_sum: 0,
    pending_count: 0,
    pending_sum: 0,
  }
  const series = stats.data?.series ?? []

  return (
    <div className="space-y-3">
      <Card>
        <CardContent className="p-4">
          <div className="flex items-center justify-between gap-2">
            <span className="flex items-center gap-2 text-sm font-semibold">
              <ShieldCheck className="size-4 text-primary" aria-hidden />
              {t('agent.role')}
            </span>
            <Badge>{roleLabel}</Badge>
          </div>

          <div className="mt-3 rounded-xl bg-muted/60 p-3">
            <p className="text-[10px] text-muted-foreground">{t('agent.balance')}</p>
            <p className="mt-0.5 text-lg font-bold">
              <Amount value={data.balance} />
            </p>
          </div>

          <div className="mt-2">
            <AgentInfoRow label={t('agent.expire')}>{expiry}</AgentInfoRow>
            <AgentInfoRow label={t('agent.discount')}>
              {t('agent.percent', { value: formatNumber(data.pricediscount ?? 0, lang) })}
            </AgentInfoRow>
            <AgentInfoRow label={t('agent.purchaseCap')}>
              {data.maxbuyagent > 0 ? (
                <Amount value={data.maxbuyagent} />
              ) : (
                t('agent.noLimit')
              )}
            </AgentInfoRow>
            <AgentInfoRow label={t('agent.memberSince')}>
              {data.register > 0 ? formatUnixDate(data.register, lang) : '—'}
            </AgentInfoRow>
            <AgentInfoRow label={t('agent.namePrefix')}>
              <bdi dir="ltr" className="font-mono">
                {data.namecustom || '—'}
              </bdi>
            </AgentInfoRow>
          </div>
        </CardContent>
      </Card>

      <AgentSection
        title={t('agent.saleLimits')}
        icon={Gauge}
        action={
          <Badge variant="muted">{t(agentPeriodKey(limits.period))}</Badge>
        }
      >
        <AgentInfoRow label={t('agent.limitMin')}>
          {limits.min > 0 ? <Amount value={limits.min} /> : t('agent.noLimit')}
        </AgentInfoRow>
        <AgentInfoRow label={t('agent.limitMax')}>
          {limits.max > 0 ? <Amount value={limits.max} /> : t('agent.noLimit')}
        </AgentInfoRow>
        <AgentInfoRow label={t('agent.limitCap')}>
          {limits.cap > 0 ? <Amount value={limits.cap} /> : t('agent.noLimit')}
        </AgentInfoRow>
        <AgentInfoRow label={t('agent.limitCurrent')}>
          <Amount value={limits.current} />
        </AgentInfoRow>
        <AgentInfoRow label={t('agent.limitRemaining')}>
          {limits.remaining === null ? t('agent.noCap') : <Amount value={limits.remaining} />}
        </AgentInfoRow>
      </AgentSection>

      <AgentSection
        title={t('agent.salesBot')}
        icon={Bot}
        action={<Badge variant={botBadge.variant}>{botBadge.label}</Badge>}
      >
        <AgentInfoRow label={t('service.username')}>
          {bot.username ? (
            <bdi dir="ltr" className="font-mono">
              @{bot.username}
            </bdi>
          ) : (
            '—'
          )}
        </AgentInfoRow>
        <AgentInfoRow label={t('agent.botSince')}>
          {bot.time > 0 ? formatUnixDate(bot.time, lang) : '—'}
        </AgentInfoRow>
      </AgentSection>

      <AgentSection
        title={t('agent.stats')}
        icon={BarChart3}
        action={
          stats.data ? (
            <Badge variant="muted">{t(agentPeriodKey(stats.data.period))}</Badge>
          ) : null
        }
      >
        {stats.isPending ? (
          <div className="grid grid-cols-2 gap-2">
            {Array.from({ length: 4 }, (_, index) => (
              <Skeleton key={index} className="h-14 rounded-xl" />
            ))}
          </div>
        ) : stats.isError || !stats.data ? (
          <ErrorState
            message={apiErrorMessage(stats.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void stats.refetch()}
          />
        ) : (
          <>
            <div className="grid grid-cols-2 gap-2">
              <AgentStatTile
                label={t('agent.turnover')}
                value={<Amount value={stats.data.turnover ?? 0} showUnit={false} />}
                hint={t('common.toman')}
              />
              <AgentStatTile
                label={t('agent.orders')}
                value={formatNumber(stats.data.orders ?? 0, lang)}
              />
              <AgentStatTile
                label={t('agent.activeServices')}
                value={formatNumber(stats.data.active_services ?? 0, lang)}
              />
              <AgentStatTile
                label={t('agent.customers')}
                value={formatNumber(stats.data.customers ?? 0, lang)}
              />
            </div>

            <div className="mt-2">
              <AgentInfoRow label={t('agent.depositsConfirmed')}>
                <Amount value={deposits.confirmed_sum} />
              </AgentInfoRow>
              <AgentInfoRow label={t('agent.depositsPending')}>
                <span className="inline-flex items-center gap-1">
                  <Badge variant="warning">{formatNumber(deposits.pending_count, lang)}</Badge>
                  <Amount value={deposits.pending_sum} />
                </span>
              </AgentInfoRow>
            </div>

            {series.length > 0 ? <SalesSeries series={series} /> : null}
          </>
        )}
      </AgentSection>
    </div>
  )
}
