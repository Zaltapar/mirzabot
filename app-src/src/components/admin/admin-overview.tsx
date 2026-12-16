import { ChevronRight, LayoutDashboard, Wallet } from 'lucide-react'
import type { ReactNode } from 'react'

import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { useAdminStats } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Amount } from '../ui/amount'
import { Card, CardContent, CardHeader, CardTitle } from '../ui/card'
import { Skeleton } from '../ui/skeleton'
import { ErrorState } from '../ui/state'

function StatTile({ label, value, hint }: { label: string; value: ReactNode; hint?: ReactNode }) {
  return (
    <div className="rounded-xl bg-muted/60 px-2 py-2 text-center">
      <p className="truncate text-[10px] text-muted-foreground">{label}</p>
      <p className="mt-0.5 truncate text-sm font-bold tabular-nums">{value}</p>
      {hint ? <p className="truncate text-[10px] text-muted-foreground">{hint}</p> : null}
    </div>
  )
}

/**
 * Platform-wide administrator overview: stat cards from
 * `admin_stats_overview` plus the pending-receipts count card, which links
 * to the Payments tab (owned by the admin screen shell via onOpenPayments).
 */
export function AdminOverview({ onOpenPayments }: { onOpenPayments: () => void }) {
  const { t, lang } = useI18n()
  const stats = useAdminStats(true)

  if (stats.isPending) {
    return (
      <div className="space-y-3" aria-busy="true" data-testid="admin-overview">
        <Skeleton className="h-28 w-full rounded-2xl" />
        <Skeleton className="h-36 w-full rounded-2xl" />
      </div>
    )
  }

  if (stats.isError || !stats.data) {
    return (
      <ErrorState
        title={t('errors.title')}
        message={apiErrorMessage(stats.error, t)}
        retryLabel={t('common.retry')}
        onRetry={() => void stats.refetch()}
      />
    )
  }

  const data = stats.data

  return (
    <div className="space-y-3" data-testid="admin-overview">
      <Card>
        <CardHeader className="flex flex-row items-center justify-between gap-2 pb-2">
          <CardTitle className="flex min-w-0 items-center gap-2 text-sm">
            <LayoutDashboard className="size-4 shrink-0 text-brand" aria-hidden />
            <span className="truncate">{t('admin.tabOverview')}</span>
          </CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-2 gap-2">
            <StatTile label={t('admin.tabUsers')} value={formatNumber(data.users ?? 0, lang)} />
            <StatTile label={t('admin.tabOrders')} value={formatNumber(data.orders ?? 0, lang)} />
            <StatTile
              label={t('admin.revenue')}
              value={<Amount value={data.revenue ?? 0} showUnit={false} />}
              hint={t('common.toman')}
            />
            <StatTile
              label={t('admin.servicesActive')}
              value={formatNumber(data.services_active ?? 0, lang)}
            />
          </div>
        </CardContent>
      </Card>

      <button
        type="button"
        aria-label={t('admin.tabPayments')}
        onClick={() => {
          haptic.selection()
          onOpenPayments()
        }}
        className="flex w-full items-center gap-3 rounded-2xl border border-border bg-card p-4 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
      >
        <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-tint text-brand">
          <Wallet className="size-4" aria-hidden />
        </span>
        <span className="min-w-0 flex-1">
          <span className="block text-sm font-semibold">{t('admin.pendingReceipts')}</span>
          <span className="mt-0.5 block text-[11px] text-muted-foreground">
            {t('admin.tabPayments')}
          </span>
        </span>
        <span className="shrink-0 text-lg font-bold tabular-nums">
          {formatNumber(data.pending_receipts ?? 0, lang)}
        </span>
        <ChevronRight className="size-4 shrink-0 text-muted-foreground rtl:rotate-180" aria-hidden />
      </button>
    </div>
  )
}
