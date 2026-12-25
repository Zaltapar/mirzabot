import { ChevronRight, Wallet } from 'lucide-react'

import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { useAdminStats } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { ErrorState, ListSkeleton } from '../ui/state'
import { AdminImports } from './admin-imports'

/**
 * Dedicated admin notifications surface: pending subscription import requests
 * (reusing AdminImports) plus a compact pending-receipts card that links to the
 * Payments tab. The full receipts console stays in Payments.
 */
export function AdminNotifications({ onOpenPayments }: { onOpenPayments: () => void }) {
  const { t, lang } = useI18n()
  const stats = useAdminStats(true)

  return (
    <div className="space-y-6" data-testid="admin-notifications">
      <section
        data-testid="admin-notifications-receipts"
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
        {stats.isPending ? (
          <ListSkeleton rows={1} />
        ) : stats.isError || !stats.data ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(stats.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void stats.refetch()}
          />
        ) : (
          <>
            <span className="shrink-0 text-lg font-bold tabular-nums">
              {formatNumber(stats.data.pending_receipts ?? 0, lang)}
            </span>
            <button
              type="button"
              data-testid="admin-notifications-open-payments"
              aria-label={t('admin.tabPayments')}
              onClick={() => {
                haptic.selection()
                onOpenPayments()
              }}
              className="shrink-0 rounded-full border border-border bg-card px-3 py-1.5 text-xs font-medium text-foreground hover:bg-muted"
            >
              {t('admin.pendingReceiptsView')}
            </button>
          </>
        )}
        <ChevronRight className="size-4 shrink-0 text-muted-foreground rtl:rotate-180" aria-hidden />
      </section>

      <AdminImports />
    </div>
  )
}
