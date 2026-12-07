import { ChevronRight, CreditCard, Search } from 'lucide-react'
import { useDeferredValue, useState } from 'react'
import { Link } from 'react-router'

import { Page } from '../components/layout/page'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { EmptyState, ErrorState, ListSkeleton } from '../components/ui/state'
import { apiErrorMessage } from '../lib/error-message'
import { useI18n } from '../lib/i18n'
import { useInvoices } from '../lib/queries'
import { useSession } from '../lib/session'
import { statusBadgeVariant, statusLabelKey } from '../lib/status'

export function ServicesScreen() {
  const { t } = useI18n()
  const session = useSession()
  const [page, setPage] = useState(1)
  const [query, setQuery] = useState('')
  const deferredQuery = useDeferredValue(query.trim())
  const invoices = useInvoices(session.status === 'ready', page, deferredQuery)

  const meta = invoices.data?.meta
  const rows = invoices.data?.invoices ?? []

  return (
    <Page title={t('services.title')} subtitle={t('services.subtitle')}>
      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <input
          type="search"
          value={query}
          onChange={(event) => {
            setQuery(event.target.value)
            setPage(1)
          }}
          placeholder={t('services.searchPlaceholder')}
          aria-label={t('common.search')}
          className="h-11 w-full rounded-xl border border-border bg-card pe-3 ps-9 text-sm outline-none transition-shadow placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring"
        />
      </div>

      <div className="mt-4">
        {session.status !== 'ready' ? (
          session.status === 'checking' ? (
            <ListSkeleton rows={3} />
          ) : (
            <EmptyState icon={CreditCard} title={t('auth.openInTelegram')} description={t('auth.openInTelegramDesc')} />
          )
        ) : invoices.isPending ? (
          <ListSkeleton rows={3} />
        ) : invoices.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(invoices.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void invoices.refetch()}
          />
        ) : rows.length === 0 ? (
          <EmptyState icon={CreditCard} title={t('services.empty')} description={t('services.emptyDesc')} />
        ) : (
          <ul className="space-y-3">
            {rows.map((invoice) => (
              <li key={invoice.username}>
                <Link
                  to={`/services/${encodeURIComponent(invoice.username)}`}
                  className="flex items-center justify-between gap-3 rounded-2xl border border-border bg-card p-4 shadow-sm transition-colors hover:bg-muted"
                >
                  <div className="min-w-0">
                    <div className="flex items-center gap-2">
                      <p className="truncate font-mono text-sm font-semibold" dir="ltr">
                        {invoice.username}
                      </p>
                      <Badge variant={statusBadgeVariant(invoice.status)}>
                        {t(statusLabelKey(invoice.status))}
                      </Badge>
                    </div>
                    <p className="mt-1 text-xs text-muted-foreground">
                      {t('service.expire')}: {invoice.expire}
                    </p>
                    {invoice.note ? (
                      <p className="mt-1 truncate text-xs text-muted-foreground">{invoice.note}</p>
                    ) : null}
                  </div>
                  <ChevronRight className="size-4 shrink-0 text-muted-foreground rtl:rotate-180" aria-hidden />
                </Link>
              </li>
            ))}
          </ul>
        )}

        {meta && meta.totalPages > 1 ? (
          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1}
              onClick={() => setPage((current) => Math.max(1, current - 1))}
            >
              {t('common.prev')}
            </Button>
            <span className="text-xs text-muted-foreground">
              {t('common.pageOf', { page: meta.currentPage, total: meta.totalPages })}
            </span>
            <Button
              variant="outline"
              size="sm"
              disabled={page >= meta.totalPages}
              onClick={() => setPage((current) => current + 1)}
            >
              {t('common.next')}
            </Button>
          </div>
        ) : null}
      </div>
    </Page>
  )
}
