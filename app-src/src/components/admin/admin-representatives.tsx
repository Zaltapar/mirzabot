import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ChevronLeft, ChevronRight, Search, UserCog } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminAdvancedSettingsSet, adminAgentRoleSet } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { formatUnixDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminAgents, useAdminUserDetail } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Amount } from '../ui/amount'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { AdminRepresentativeDetail } from './admin-representative-detail'

const PAGE_LIMIT = 20
const ROLE_SCOPE = 'admin-agent-role'
const GLOBAL_FLOOR_MAX = 2147483647

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

type RepresentativeRole = 'n' | 'n2'

/**
 * Agents tab: representative list with global stats, search/role/status
 * filters and paging over `admin_agents_list`, plus an id lookup that adds the
 * representative role (n/n2) after an explicit confirmation. The sales-bot
 * token is never rendered - rows only show the public bot username.
 */
export function AdminRepresentatives() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const [search, setSearch] = useState('')
  const [role, setRole] = useState('all')
  const [status, setStatus] = useState('all')
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<string | null>(null)
  const [targetInput, setTargetInput] = useState('')
  const [lookupId, setLookupId] = useState('')
  const [addRole, setAddRole] = useState<RepresentativeRole>('n')
  const [addConfirm, setAddConfirm] = useState(false)

  const q = useDebouncedValue(toLatinDigits(search).trim(), 300)

  useEffect(() => {
    setPage(1)
  }, [q, role, status])

  const agents = useAdminAgents(true, {
    q,
    agent: role === 'all' ? undefined : role,
    status: status === 'all' ? undefined : status,
    page,
    limit: PAGE_LIMIT,
  })
  const stats = agents.data?.stats
  const rows = agents.data?.items ?? []
  const pages = agents.data?.total_pages ?? 0
  const totalPages = Math.max(pages, 1)

  const lookup = useAdminUserDetail(lookupId !== '', lookupId)

  // The global floor draft mirrors the list DTO: it re-syncs only when the
  // server value changes, so a background refetch never overwrites an edit.
  const savedGlobalFloor = agents.data?.global_floor ?? 0
  const [globalFloor, setGlobalFloor] = useState(() => String(savedGlobalFloor))
  const [globalFloorError, setGlobalFloorError] = useState('')

  useEffect(() => {
    setGlobalFloor(String(savedGlobalFloor))
  }, [savedGlobalFloor])

  const globalFloorValue = Number(toLatinDigits(globalFloor).trim() || '0')
  const globalFloorValid =
    Number.isSafeInteger(globalFloorValue) &&
    globalFloorValue >= 0 &&
    globalFloorValue <= GLOBAL_FLOOR_MAX
  const globalFloorErrorText = globalFloorValid
    ? globalFloorError
    : t('admin.repsGlobalFloorInvalid')

  const saveGlobalFloor = useMutation({
    mutationFn: () => adminAdvancedSettingsSet('runtime', { global_floor: globalFloorValue }),
    onSuccess: () => {
      setGlobalFloorError('')
      haptic.notification('success')
      toast.success(t('admin.repsSaved'))
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (error) => {
      haptic.notification('error')
      setGlobalFloorError(
        error instanceof ApiError && error.message === 'invalid'
          ? t('admin.repsGlobalFloorInvalid')
          : apiErrorMessage(error, t),
      )
    },
  })

  const addRoleMutation = useMutation({
    mutationFn: (vars: { target: string; role: RepresentativeRole }) =>
      adminAgentRoleSet(
        vars.target,
        vars.role,
        {},
        persistentIdempotencyKey(ROLE_SCOPE, JSON.stringify(vars)),
      ),
    onSuccess: (_result, vars) => {
      clearIdempotencyKey(ROLE_SCOPE, JSON.stringify(vars))
      haptic.notification('success')
      toast.success(t('admin.repsSaved'))
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      setAddConfirm(false)
      setTargetInput('')
      setLookupId('')
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(apiErrorMessage(error, t))
    },
  })

  const statTiles: Array<{ label: string; value: string }> = [
    { label: t('admin.repsStatsTotal'), value: formatNumber(stats?.total ?? 0, lang) },
    {
      label: t('admin.depositRole.n') + ' + ' + t('admin.depositRole.n2'),
      value: formatNumber((stats?.normal ?? 0) + (stats?.senior ?? 0), lang),
    },
    { label: t('admin.repsStatsPending'), value: formatNumber(stats?.pending_requests ?? 0, lang) },
    { label: t('admin.repsStatsBalance'), value: formatNumber(stats?.total_balance ?? 0, lang) },
  ]

  return (
    <div className="space-y-4" data-testid="admin-representatives">
      <section className="space-y-1">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <UserCog className="size-4 text-brand" aria-hidden />
          {t('admin.repsTitle')}
        </h2>
        <p className="text-xs text-muted-foreground">{t('admin.repsDesc')}</p>
      </section>

      <section
        className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
        data-testid="admin-reps-global-floor"
      >
        <div className="flex items-end gap-2">
          <div className="flex-1 space-y-1">
            <Label htmlFor="admin-reps-global-floor">{t('admin.repsGlobalFloor')}</Label>
            <Input
              id="admin-reps-global-floor"
              dir="ltr"
              inputMode="numeric"
              autoComplete="off"
              value={globalFloor}
              onChange={(event) => {
                setGlobalFloor(event.target.value)
                setGlobalFloorError('')
              }}
              data-testid="admin-reps-global-floor-input"
            />
          </div>
          <Button
            type="button"
            disabled={
              saveGlobalFloor.isPending ||
              !globalFloorValid ||
              globalFloorValue === savedGlobalFloor
            }
            onClick={() => saveGlobalFloor.mutate()}
            data-testid="admin-reps-global-floor-save"
          >
            {t('common.save')}
          </Button>
        </div>
        <p className="text-[11px] text-muted-foreground">{t('admin.repsGlobalFloorHint')}</p>
        {globalFloorErrorText ? (
          <p
            className="text-xs text-destructive"
            role="alert"
            data-testid="admin-reps-global-floor-error"
          >
            {globalFloorErrorText}
          </p>
        ) : null}
      </section>

      <div className="grid grid-cols-2 gap-2" data-testid="admin-reps-stats">
        {statTiles.map((tile) => (
          <div key={tile.label} className="rounded-2xl border border-border bg-card p-3 shadow-sm">
            <p className="text-[11px] text-muted-foreground">{tile.label}</p>
            <p className="mt-1 text-base font-bold tabular-nums">{tile.value}</p>
          </div>
        ))}
      </div>

      <div className="space-y-2">
        <div className="relative">
          <Search
            className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
            aria-hidden
          />
          <Input
            id="admin-reps-search"
            type="search"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder={t('admin.repsSearch')}
            aria-label={t('admin.repsSearch')}
            className="h-11 pe-3 ps-9"
            data-testid="admin-reps-search"
          />
        </div>
        <div className="grid grid-cols-2 gap-2">
          <div className="space-y-1">
            <Label htmlFor="admin-reps-role-filter">{t('admin.agent')}</Label>
            <select
              id="admin-reps-role-filter"
              className={SELECT_CLASS}
              value={role}
              onChange={(event) => setRole(event.target.value)}
              data-testid="admin-reps-role-filter"
            >
              <option value="all">{t('admin.repsAll')}</option>
              <option value="n">{t('admin.depositRole.n')}</option>
              <option value="n2">{t('admin.depositRole.n2')}</option>
            </select>
          </div>
          <div className="space-y-1">
            <Label htmlFor="admin-reps-status-filter">{t('admin.repsStatus')}</Label>
            <select
              id="admin-reps-status-filter"
              className={SELECT_CLASS}
              value={status}
              onChange={(event) => setStatus(event.target.value)}
              data-testid="admin-reps-status-filter"
            >
              <option value="all">{t('admin.repsAll')}</option>
              <option value="Active">{t('admin.userStatus.active')}</option>
              <option value="block">{t('admin.userStatus.blocked')}</option>
            </select>
          </div>
        </div>
      </div>

      {agents.isPending ? (
        <ListSkeleton rows={4} />
      ) : agents.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(agents.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void agents.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState icon={UserCog} title={t('admin.repsEmpty')} />
      ) : (
        <>
          <p className="text-[11px] text-muted-foreground">
            {t('services.showingCount', {
              loaded: formatNumber(rows.length, lang),
              total: formatNumber(agents.data?.total ?? rows.length, lang),
            })}
          </p>
          <ul className="space-y-2">
            {rows.map((item) => (
              <li key={item.user_id}>
                <button
                  type="button"
                  data-testid={`admin-reps-row-${item.user_id}`}
                  onClick={() => {
                    haptic.selection()
                    setSelected(item.user_id)
                  }}
                  className="w-full space-y-2 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                >
                  <span className="flex items-start justify-between gap-2">
                    <span className="min-w-0 flex-1">
                      <bdi dir="ltr" className="block truncate font-mono text-sm font-semibold">
                        {item.username || item.user_id}
                      </bdi>
                      <span dir="ltr" className="block font-mono text-[11px] text-muted-foreground">
                        {item.user_id}
                      </span>
                    </span>
                    <span className="flex shrink-0 flex-col items-end gap-1">
                      <Badge variant={item.role === 'n2' ? 'success' : 'default'}>
                        {t(`admin.depositRole.${item.role}` as TranslationKey)}
                      </Badge>
                      <Amount value={item.balance} showUnit={false} className="text-xs font-bold" />
                    </span>
                  </span>
                  <span className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-muted-foreground">
                    <span dir="ltr">
                      {t('admin.repsDiscount')}: {formatNumber(item.discount, lang)}
                    </span>
                    <span aria-hidden>·</span>
                    <span dir="ltr">
                      {t('admin.repsCreditCap')}: {formatNumber(item.credit_cap, lang)}
                    </span>
                    <span aria-hidden>·</span>
                    <span>
                      {t('admin.repsExpire')}:{' '}
                      {item.expire !== null ? formatUnixDate(item.expire, lang) : '—'}
                    </span>
                  </span>
                  <span className="block text-[11px] text-muted-foreground" dir="ltr">
                    {item.bot.exists && item.bot.username !== ''
                      ? `@${item.bot.username}`
                      : t('admin.repsNoBot')}
                  </span>
                </button>
              </li>
            ))}
          </ul>

          <div className="flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              data-testid="admin-reps-prev"
              disabled={page <= 1 || agents.isFetching}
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
              data-testid="admin-reps-next"
              disabled={pages === 0 || page >= pages || agents.isFetching}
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

      <section
        className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
        data-testid="admin-reps-add-role"
      >
        <div className="flex items-center gap-1">
          <h3 className="text-sm font-semibold">{t('admin.repsAddRole')}</h3>
          <HelpMark label={t('help.rep.role.title')} title={t('help.rep.role.title')}>
            {t('help.rep.role.body')}
          </HelpMark>
        </div>
        <div className="space-y-1">
          <Label htmlFor="admin-reps-add-target">{t('admin.repsTargetId')}</Label>
          <div className="flex gap-2">
            <Input
              id="admin-reps-add-target"
              dir="ltr"
              inputMode="numeric"
              autoComplete="off"
              value={targetInput}
              onChange={(event) => {
                setTargetInput(event.target.value)
                setLookupId('')
              }}
              data-testid="admin-reps-add-target"
            />
            <Button
              variant="outline"
              data-testid="admin-reps-add-lookup"
              disabled={toLatinDigits(targetInput).trim() === ''}
              onClick={() => {
                haptic.selection()
                setLookupId(toLatinDigits(targetInput).trim())
              }}
            >
              {t('common.search')}
            </Button>
          </div>
        </div>
        {lookupId !== '' ? (
          lookup.isPending ? (
            <ListSkeleton rows={1} />
          ) : lookup.isError ? (
            <p className="text-xs text-destructive">{apiErrorMessage(lookup.error, t)}</p>
          ) : lookup.data ? (
            <div className="space-y-2" data-testid="admin-reps-add-result">
              <p className="text-xs text-muted-foreground">
                <bdi dir="ltr" className="font-mono text-foreground">
                  {lookup.data.username || lookup.data.id}
                </bdi>{' '}
                · {t(`admin.depositRole.${lookup.data.agent}` as TranslationKey)}
              </p>
              <div className="space-y-1">
                <Label htmlFor="admin-reps-add-role">{t('admin.agent')}</Label>
                <select
                  id="admin-reps-add-role"
                  className={SELECT_CLASS}
                  value={addRole}
                  onChange={(event) => setAddRole(event.target.value as RepresentativeRole)}
                  data-testid="admin-reps-add-role"
                >
                  <option value="n">{t('admin.depositRole.n')}</option>
                  <option value="n2">{t('admin.depositRole.n2')}</option>
                </select>
              </div>
              <Button
                className="w-full"
                data-testid="admin-reps-add-confirm"
                onClick={() => setAddConfirm(true)}
              >
                {t('admin.repsAddRole')}
              </Button>
            </div>
          ) : null
        ) : null}
      </section>

      {addConfirm && lookup.data ? (
        <ConfirmSheet
          title={t('admin.repsAddRole')}
          description={`${lookup.data.username || lookupId} (${lookupId}) → ${t(`admin.depositRole.${addRole}` as TranslationKey)}`}
          confirmLabel={t('admin.repsAddRole')}
          pending={addRoleMutation.isPending}
          onConfirm={() => addRoleMutation.mutate({ target: lookupId, role: addRole })}
          onClose={() => setAddConfirm(false)}
        />
      ) : null}

      <AdminRepresentativeDetail targetUserId={selected} onClose={() => setSelected(null)} />
    </div>
  )
}
