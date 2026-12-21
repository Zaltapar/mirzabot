import { ChevronLeft, ChevronRight, Search, UserRound } from 'lucide-react'
import { useEffect, useState } from 'react'

import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { useAdminUsers } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { AdminUserDetailSheet } from './admin-user-detail'

const PAGE_LIMIT = 10

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

const USER_STATUS_OPTIONS: Array<{ value: string; labelKey: TranslationKey }> = [
  { value: 'all', labelKey: 'admin.userStatus.all' },
  { value: 'Active', labelKey: 'admin.userStatus.active' },
  { value: 'block', labelKey: 'admin.userStatus.blocked' },
]
const USER_AGENT_OPTIONS: Array<{ value: string; labelKey: TranslationKey }> = [
  { value: 'all', labelKey: 'admin.agentFilter.all' },
  { value: 'f', labelKey: 'admin.depositRole.f' },
  { value: 'n', labelKey: 'admin.depositRole.n' },
  { value: 'n2', labelKey: 'admin.depositRole.n2' },
]
const USER_CUSTOMER_OPTIONS: Array<{ value: string; labelKey: TranslationKey }> = [
  { value: 'all', labelKey: 'admin.customerFilter.all' },
  { value: 'customer', labelKey: 'admin.customerFilter.customer' },
  { value: 'notcustomer', labelKey: 'admin.customerFilter.notcustomer' },
]

/**
 * Administrator user list: q/phone/uuid lookups plus status/agent/customer and
 * balance-range filters with prev/next paging over `admin_users_list`. The
 * backend reports `pages: 0` for an empty result set, so the pager treats 0 as
 * "no next page" instead of page 1 of 0.
 */
export function AdminUsers() {
  const { t, lang } = useI18n()
  const [query, setQuery] = useState('')
  const [phone, setPhone] = useState('')
  const [uuid, setUuid] = useState('')
  const [status, setStatus] = useState('all')
  const [agent, setAgent] = useState('all')
  const [customer, setCustomer] = useState('all')
  const [minBalance, setMinBalance] = useState('')
  const [maxBalance, setMaxBalance] = useState('')
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<string | null>(null)

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  const phoneSearch = useDebouncedValue(toLatinDigits(phone).trim(), 300)
  const uuidSearch = useDebouncedValue(toLatinDigits(uuid).trim(), 300)
  const minBalanceSearch = useDebouncedValue(toLatinDigits(minBalance).trim(), 300)
  const maxBalanceSearch = useDebouncedValue(toLatinDigits(maxBalance).trim(), 300)

  useEffect(() => {
    setPage(1)
  }, [search, phoneSearch, uuidSearch, status, agent, customer, minBalanceSearch, maxBalanceSearch])

  const users = useAdminUsers(true, {
    q: search,
    phone: phoneSearch,
    uuid: uuidSearch,
    page,
    limit: PAGE_LIMIT,
    status: status === 'all' ? undefined : status,
    agent: agent === 'all' ? undefined : agent,
    customer: customer === 'all' ? undefined : customer,
    minBalance: minBalanceSearch,
    maxBalance: maxBalanceSearch,
  })
  const rows = users.data?.items ?? []
  const total = users.data?.total ?? rows.length
  const pages = users.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  return (
    <div className="space-y-3" data-testid="admin-users">
      <div className="space-y-2">
        <div className="flex items-center gap-2">
          <div className="relative min-w-0 flex-1">
            <Search
              className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
              aria-hidden
            />
            <Input
              id="admin-user-search"
              type="search"
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder={t('admin.searchUsers')}
              aria-label={t('common.search')}
              className="h-11 pe-3 ps-9"
            />
          </div>
          <HelpMark label={t('help.filters.users.title')} title={t('help.filters.users.title')}>
            {t('help.filters.users.body')}
          </HelpMark>
        </div>
        <div className="grid grid-cols-2 gap-2">
          <div className="space-y-1">
            <Label htmlFor="admin-user-phone">{t('account.phone')}</Label>
            <Input
              id="admin-user-phone"
              dir="ltr"
              inputMode="tel"
              autoComplete="off"
              value={phone}
              onChange={(event) => setPhone(event.target.value)}
              placeholder={t('admin.searchPhone')}
            />
          </div>
          <div className="space-y-1">
            <Label htmlFor="admin-user-uuid">{t('admin.uuidLabel')}</Label>
            <Input
              id="admin-user-uuid"
              dir="ltr"
              autoComplete="off"
              value={uuid}
              onChange={(event) => setUuid(event.target.value)}
              placeholder={t('admin.searchUuid')}
            />
          </div>
        </div>
        <div className="grid grid-cols-3 gap-2">
          <div className="space-y-1">
            <Label htmlFor="admin-user-status-filter">{t('admin.userStatusFilter')}</Label>
            <select
              id="admin-user-status-filter"
              className={SELECT_CLASS}
              value={status}
              onChange={(event) => setStatus(event.target.value)}
            >
              {USER_STATUS_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {t(option.labelKey)}
                </option>
              ))}
            </select>
          </div>
          <div className="space-y-1">
            <Label htmlFor="admin-user-agent-filter">{t('admin.agentFilter')}</Label>
            <select
              id="admin-user-agent-filter"
              className={SELECT_CLASS}
              value={agent}
              onChange={(event) => setAgent(event.target.value)}
            >
              {USER_AGENT_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {t(option.labelKey)}
                </option>
              ))}
            </select>
          </div>
          <div className="space-y-1">
            <Label htmlFor="admin-user-customer-filter">{t('admin.customerFilter')}</Label>
            <select
              id="admin-user-customer-filter"
              className={SELECT_CLASS}
              value={customer}
              onChange={(event) => setCustomer(event.target.value)}
            >
              {USER_CUSTOMER_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {t(option.labelKey)}
                </option>
              ))}
            </select>
          </div>
        </div>
        <div className="grid grid-cols-2 gap-2">
          <div className="space-y-1">
            <Label htmlFor="admin-user-min-balance">{t('admin.minBalance')}</Label>
            <Input
              id="admin-user-min-balance"
              dir="ltr"
              autoComplete="off"
              value={minBalance}
              onChange={(event) => setMinBalance(event.target.value)}
            />
          </div>
          <div className="space-y-1">
            <Label htmlFor="admin-user-max-balance">{t('admin.maxBalance')}</Label>
            <Input
              id="admin-user-max-balance"
              dir="ltr"
              autoComplete="off"
              value={maxBalance}
              onChange={(event) => setMaxBalance(event.target.value)}
            />
          </div>
        </div>
      </div>

      {users.isPending ? (
        <ListSkeleton rows={4} />
      ) : users.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(users.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void users.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={UserRound}
          title={t('admin.usersEmpty')}
          description={t('admin.usersEmptyDesc')}
        />
      ) : (
        <>
          <p className="text-[11px] text-muted-foreground">
            {t('services.showingCount', {
              loaded: formatNumber(rows.length, lang),
              total: formatNumber(total, lang),
            })}
          </p>
          <ul className="space-y-2">
            {rows.map((item) => {
              const blocked = item.user_status.trim().toLowerCase() === 'block'
              return (
                <li key={item.id}>
                  <button
                    type="button"
                    onClick={() => {
                      haptic.selection()
                      setSelected(item.id)
                    }}
                    className="flex w-full items-center gap-3 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                  >
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-tint text-brand">
                      <UserRound className="size-4" aria-hidden />
                    </span>
                    <span className="min-w-0 flex-1">
                      <bdi dir="ltr" className="block truncate font-mono text-sm font-semibold">
                        {item.username || item.id}
                      </bdi>
                      <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-muted-foreground">
                        <span dir="ltr">{item.phone || '—'}</span>
                        <span aria-hidden>·</span>
                        <span>
                          {item.register > 0 ? formatUnixDate(item.register, lang) : '—'}
                        </span>
                      </span>
                    </span>
                    <span className="shrink-0 text-end">
                      <Amount value={item.balance} showUnit={false} className="text-sm font-bold" />
                      <span className="mt-0.5 block">
                        <Badge variant={blocked ? 'destructive' : 'muted'}>
                          {item.user_status === 'Active'
                            ? t('admin.userStatus.active')
                            : item.user_status === 'block'
                              ? t('admin.userStatus.blocked')
                              : item.user_status || '—'}
                        </Badge>
                      </span>
                    </span>
                    <ChevronRight
                      className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
                      aria-hidden
                    />
                  </button>
                </li>
              )
            })}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || users.isFetching}
              onClick={() => {
                haptic.selection()
                setPage((value) => Math.max(1, value - 1))
              }}
            >
              <ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />
              {t('common.prev')}
            </Button>
            <span className="text-[11px] text-muted-foreground">
              {t('common.pageOf', {
                page: formatNumber(page, lang),
                total: formatNumber(totalPages, lang),
              })}
            </span>
            <Button
              variant="outline"
              size="sm"
              disabled={pages === 0 || page >= pages || users.isFetching}
              onClick={() => {
                haptic.selection()
                if (pages > 0) setPage((value) => Math.min(pages, value + 1))
              }}
            >
              {t('common.next')}
              <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
            </Button>
          </div>
        </>
      )}

      <AdminUserDetailSheet targetUserId={selected} onClose={() => setSelected(null)} />
    </div>
  )
}
