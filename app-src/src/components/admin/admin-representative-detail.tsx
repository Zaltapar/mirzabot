import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import {
  AGENT_SALE_PERIODS,
  adminAgentRequestDecide,
  adminAgentRoleSet,
  adminAgentSaleLimitsSet,
  adminAgentUpdate,
  type AdminAgentSaleLimitsInput,
  type AdminAgentUpdateInput,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import {
  useAdminAgentDetail,
  useAdminAgentRequests,
  useAdminPanels,
} from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { AdminAgentCredentials } from './admin-agent-credentials'

const DECIDE_SCOPE = 'admin-agent-request-decide'
const REMOVE_SCOPE = 'admin-agent-role-remove'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

const PERIOD_KEYS: Record<string, TranslationKey> = {
  none: 'admin.repsPeriodNone',
  daily: 'admin.repsPeriodDaily',
  monthly: 'admin.repsPeriodMonthly',
}

function intText(value: string): number {
  return Number(toLatinDigits(value).trim() || '0')
}

/** Maps representative-mutation guard failures to readable dictionary copy. */
function representativeErrorMessage(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    switch (error.message) {
      case 'not_found':
        return t('admin.repErrorNotFound')
      case 'not_agent':
        return t('admin.repErrorNotAgent')
      case 'bot_not_found':
        return t('admin.repErrorBotNotFound')
      case 'price_below_min':
        return t('admin.repErrorPriceBelowMin')
      case 'max_below_min':
        return t('admin.repErrorMaxBelowMin')
      case 'cap_below_current': {
        const payload = error.payload as { obj?: { current?: unknown } } | undefined
        const current = payload?.obj?.current
        return t('admin.repErrorCapBelowCurrent', {
          current: current === undefined || current === null ? '0' : String(current),
        })
      }
      case 'floor_above_cap':
        return t('admin.repErrorFloorAboveCap')
      case 'already_reviewed':
        return t('admin.repErrorAlreadyReviewed')
      case 'invalid':
        return t('admin.actionInvalid')
      default:
        break
    }
  }
  return apiErrorMessage(error, t)
}

/**
 * Representative detail sheet: profile settings, sale limits, the sales-bot
 * section (prices, hidden panels, login codes, referrals and the scoped
 * credential cards), the approval queue and the confirmed role removal.
 * Every write goes through the P3a mutations and invalidates the admin cache.
 */
export function AdminRepresentativeDetail({
  targetUserId,
  onClose,
}: {
  targetUserId: string | null
  onClose: () => void
}) {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const id = targetUserId ?? ''
  const open = targetUserId !== null

  const detail = useAdminAgentDetail(open, id)
  const panels = useAdminPanels(open)
  const requests = useAdminAgentRequests(open, 'waiting')
  const data = detail.data

  const [discount, setDiscount] = useState('')
  const [creditCap, setCreditCap] = useState('')
  const [expireDays, setExpireDays] = useState('')
  const [namecustom, setNamecustom] = useState('')
  const [pricevolume, setPricevolume] = useState('')
  const [pricetime, setPricetime] = useState('')
  const [minpricevolume, setMinpricevolume] = useState('')
  const [minpricetime, setMinpricetime] = useState('')
  const [hiddenPanels, setHiddenPanels] = useState<string[]>([])
  const [saleMin, setSaleMin] = useState('')
  const [saleMax, setSaleMax] = useState('')
  const [salePeriod, setSalePeriod] = useState('none')
  const [saleCap, setSaleCap] = useState('')
  const [saleFloor, setSaleFloor] = useState('')
  const [approveRole, setApproveRole] = useState<'n' | 'n2'>('n')
  const [removeTyped, setRemoveTyped] = useState('')
  const [removeConfirm, setRemoveConfirm] = useState(false)

  // Per-representative drafts must not leak when the sheet switches targets.
  useEffect(() => {
    setRemoveTyped('')
    setRemoveConfirm(false)
    setApproveRole('n')
  }, [targetUserId])

  useEffect(() => {
    if (!data) return
    setDiscount(String(data.discount))
    setCreditCap(String(data.credit_cap))
    setExpireDays(
      String(
        data.expire
          ? Math.max(0, Math.ceil((data.expire - Math.floor(Date.now() / 1000)) / 86400))
          : 0,
      ),
    )
    setNamecustom(data.namecustom === 'none' ? '' : data.namecustom)
    setPricevolume(String(data.bot_settings.prices.pricevolume))
    setPricetime(String(data.bot_settings.prices.pricetime))
    setMinpricevolume(String(data.bot_settings.prices.minpricevolume))
    setMinpricetime(String(data.bot_settings.prices.minpricetime))
    setHiddenPanels([...data.bot_settings.hidden_panels])
    setSaleMin(String(data.sale_limits.min))
    setSaleMax(String(data.sale_limits.max))
    setSalePeriod(data.sale_limits.period)
    setSaleCap(String(data.sale_limits.cap))
    setSaleFloor(String(data.sale_limits.floor))
  }, [data])

  const invalidate = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const update = useMutation({
    mutationFn: (input: AdminAgentUpdateInput) => adminAgentUpdate(id, input),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.repsSaved'))
      invalidate()
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(representativeErrorMessage(error, t))
    },
  })

  const saveLimits = useMutation({
    mutationFn: (input: AdminAgentSaleLimitsInput) => adminAgentSaleLimitsSet(id, input),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.repsSaved'))
      invalidate()
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(representativeErrorMessage(error, t))
    },
  })

  const decide = useMutation({
    mutationFn: (vars: { requestId: string; decision: 'accept' | 'reject'; type?: 'n' | 'n2' }) =>
      adminAgentRequestDecide(
        vars.requestId,
        vars.decision,
        { type: vars.type },
        persistentIdempotencyKey(DECIDE_SCOPE, JSON.stringify(vars)),
      ),
    onSuccess: (_result, vars) => {
      clearIdempotencyKey(DECIDE_SCOPE, JSON.stringify(vars))
      haptic.notification('success')
      toast.success(t('admin.repsRequestReviewed'))
      invalidate()
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(representativeErrorMessage(error, t))
    },
  })

  const removeRole = useMutation({
    mutationFn: (vars: { target: string; confirm: string }) =>
      adminAgentRoleSet(
        vars.target,
        'f',
        { confirmUserId: vars.confirm },
        persistentIdempotencyKey(REMOVE_SCOPE, vars.target),
      ),
    onSuccess: (_result, vars) => {
      clearIdempotencyKey(REMOVE_SCOPE, vars.target)
      haptic.notification('success')
      toast.success(t('admin.repsSaved'))
      invalidate()
      setRemoveConfirm(false)
      setRemoveTyped('')
      onClose()
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(representativeErrorMessage(error, t))
    },
  })

  const profileChanged =
    !!data &&
    (intText(discount) !== data.discount ||
      intText(creditCap) !== data.credit_cap ||
      intText(expireDays) !==
        (data.expire
          ? Math.max(0, Math.ceil((data.expire - Math.floor(Date.now() / 1000)) / 86400))
          : 0) ||
      (namecustom.trim() !== '' && namecustom.trim() !== data.namecustom))
  const botChanged =
    !!data &&
    (intText(pricevolume) !== data.bot_settings.prices.pricevolume ||
      intText(pricetime) !== data.bot_settings.prices.pricetime ||
      intText(minpricevolume) !== data.bot_settings.prices.minpricevolume ||
      intText(minpricetime) !== data.bot_settings.prices.minpricetime ||
      hiddenPanels.length !== data.bot_settings.hidden_panels.length ||
      hiddenPanels.some((name) => !data.bot_settings.hidden_panels.includes(name)))
  const limitsChanged =
    !!data &&
    (intText(saleMin) !== data.sale_limits.min ||
      intText(saleMax) !== data.sale_limits.max ||
      salePeriod !== data.sale_limits.period ||
      intText(saleCap) !== data.sale_limits.cap ||
      intText(saleFloor) !== data.sale_limits.floor)

  const saveProfile = () => {
    if (!data) return
    const input: AdminAgentUpdateInput = {}
    if (intText(discount) !== data.discount) input.discount = intText(discount)
    if (intText(creditCap) !== data.credit_cap) input.creditCap = intText(creditCap)
    const currentExpireDays = data.expire
      ? Math.max(0, Math.ceil((data.expire - Math.floor(Date.now() / 1000)) / 86400))
      : 0
    if (intText(expireDays) !== currentExpireDays) input.expireDays = intText(expireDays)
    const cleanNamecustom = namecustom.trim()
    if (cleanNamecustom !== '' && cleanNamecustom !== data.namecustom) {
      input.namecustom = cleanNamecustom
    }
    update.mutate(input)
  }

  const saveBot = () => {
    if (!data) return
    const input: AdminAgentUpdateInput = {}
    const prices = data.bot_settings.prices
    if (intText(pricevolume) !== prices.pricevolume) input.botPricevolume = intText(pricevolume)
    if (intText(pricetime) !== prices.pricetime) input.botPricetime = intText(pricetime)
    if (intText(minpricevolume) !== prices.minpricevolume) {
      input.botMinpricevolume = intText(minpricevolume)
    }
    if (intText(minpricetime) !== prices.minpricetime) {
      input.botMinpricetime = intText(minpricetime)
    }
    const hiddenChanged =
      hiddenPanels.length !== data.bot_settings.hidden_panels.length ||
      hiddenPanels.some((name) => !data.bot_settings.hidden_panels.includes(name))
    if (hiddenChanged) input.hiddenPanels = hiddenPanels
    update.mutate(input)
  }

  const togglePanel = (name: string) => {
    setHiddenPanels((current) =>
      current.includes(name) ? current.filter((item) => item !== name) : [...current, name],
    )
  }

  const panelNames = (panels.data?.items ?? []).map((panel) => panel.name)
  const queue = requests.data?.items ?? []
  const botExists = data?.bot_settings.exists === true

  return (
    <>
      <Sheet
        open={open}
        onClose={onClose}
        canClose={!removeRole.isPending}
        title={data ? `${data.username || id} (${id})` : id}
        description={t('admin.repsTitle')}
      >
        {detail.isPending ? (
          <ListSkeleton rows={5} />
        ) : detail.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(detail.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void detail.refetch()}
          />
        ) : data ? (
          <div className="space-y-5" data-testid="admin-rep-detail">
            <div className="flex flex-wrap items-center gap-2">
              <Badge variant={data.role === 'n2' ? 'success' : 'default'}>
                {t(`admin.depositRole.${data.role}` as TranslationKey)}
              </Badge>
              <Badge variant="muted">
                {data.user_status === 'Active'
                  ? t('admin.userStatus.active')
                  : t('admin.userStatus.blocked')}
              </Badge>
              <span dir="ltr" className="font-mono text-xs text-muted-foreground">
                {formatNumber(data.balance, lang)}
              </span>
              <span className="text-[11px] text-muted-foreground">
                {t('admin.repsReferrals')}: {formatNumber(data.affiliates.count, lang)}
              </span>
            </div>

            <section className="space-y-2 rounded-2xl border border-border p-3">
              <h3 className="text-sm font-semibold">{t('admin.userTitle')}</h3>
              <div className="grid grid-cols-2 gap-2">
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-discount">{t('admin.repsDiscount')}</Label>
                  <Input
                    id="admin-rep-discount"
                    dir="ltr"
                    inputMode="numeric"
                    value={discount}
                    onChange={(event) => setDiscount(event.target.value)}
                    data-testid="admin-rep-discount"
                  />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-credit-cap">{t('admin.repsCreditCap')}</Label>
                  <Input
                    id="admin-rep-credit-cap"
                    dir="ltr"
                    inputMode="numeric"
                    value={creditCap}
                    onChange={(event) => setCreditCap(event.target.value)}
                    data-testid="admin-rep-credit-cap"
                  />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-expire-days">{t('admin.repsExpireDays')}</Label>
                  <Input
                    id="admin-rep-expire-days"
                    dir="ltr"
                    inputMode="numeric"
                    value={expireDays}
                    onChange={(event) => setExpireDays(event.target.value)}
                    data-testid="admin-rep-expire-days"
                  />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-namecustom">{t('admin.repsNamecustom')}</Label>
                  <Input
                    id="admin-rep-namecustom"
                    dir="ltr"
                    autoComplete="off"
                    value={namecustom}
                    onChange={(event) => setNamecustom(event.target.value)}
                    data-testid="admin-rep-namecustom"
                  />
                </div>
              </div>
              <Button
                className="w-full"
                data-testid="admin-rep-profile-save"
                disabled={update.isPending || !profileChanged}
                onClick={saveProfile}
              >
                {update.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </section>

            <section className="space-y-2 rounded-2xl border border-border p-3">
              <div className="flex items-center gap-1">
                <h3 className="text-sm font-semibold">{t('admin.repsSaleLimits')}</h3>
                <HelpMark
                  label={t('help.rep.saleLimits.title')}
                  title={t('help.rep.saleLimits.title')}
                >
                  {t('help.rep.saleLimits.body')}
                </HelpMark>
              </div>
              <div className="grid grid-cols-2 gap-2">
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-limit-min">{t('admin.repsSaleMin')}</Label>
                  <Input
                    id="admin-rep-limit-min"
                    dir="ltr"
                    inputMode="numeric"
                    value={saleMin}
                    onChange={(event) => setSaleMin(event.target.value)}
                    data-testid="admin-rep-limit-min"
                  />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-limit-max">{t('admin.repsSaleMax')}</Label>
                  <Input
                    id="admin-rep-limit-max"
                    dir="ltr"
                    inputMode="numeric"
                    value={saleMax}
                    onChange={(event) => setSaleMax(event.target.value)}
                    data-testid="admin-rep-limit-max"
                  />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-limit-period">{t('admin.repsSalePeriod')}</Label>
                  <select
                    id="admin-rep-limit-period"
                    className={SELECT_CLASS}
                    value={salePeriod}
                    onChange={(event) => setSalePeriod(event.target.value)}
                    data-testid="admin-rep-limit-period"
                  >
                    {AGENT_SALE_PERIODS.map((period) => (
                      <option key={period} value={period}>
                        {t(PERIOD_KEYS[period] ?? 'admin.repsPeriodNone')}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="space-y-1">
                  <Label htmlFor="admin-rep-limit-cap">{t('admin.repsSaleCap')}</Label>
                  <Input
                    id="admin-rep-limit-cap"
                    dir="ltr"
                    inputMode="numeric"
                    value={saleCap}
                    onChange={(event) => setSaleCap(event.target.value)}
                    data-testid="admin-rep-limit-cap"
                  />
                </div>
                <div className="col-span-2 space-y-1">
                  <Label htmlFor="admin-rep-limit-floor">{t('admin.repsSaleFloor')}</Label>
                  <Input
                    id="admin-rep-limit-floor"
                    dir="ltr"
                    inputMode="numeric"
                    value={saleFloor}
                    onChange={(event) => setSaleFloor(event.target.value)}
                    data-testid="admin-rep-limit-floor"
                  />
                  <p className="text-[11px] text-muted-foreground">{t('admin.repsFloorHint')}</p>
                </div>
              </div>
              <p className="text-[11px] text-muted-foreground" data-testid="admin-rep-limit-current">
                {t('admin.repsSaleCurrent')}: {formatNumber(data.sale_limits.current, lang)}
                {data.sale_limits.remaining !== null
                  ? ` · ${formatNumber(data.sale_limits.remaining, lang)}`
                  : ''}
              </p>
              <Button
                className="w-full"
                data-testid="admin-rep-limits-save"
                disabled={saveLimits.isPending || !limitsChanged}
                onClick={() => {
                  if (!data) return
                  // Send only the edited fields: the API restarts the period
                  // markers whenever floor or period is present, so resending
                  // an unchanged value would reset them on a cap-only edit.
                  const input: AdminAgentSaleLimitsInput = {}
                  if (intText(saleMin) !== data.sale_limits.min) input.min = intText(saleMin)
                  if (intText(saleMax) !== data.sale_limits.max) input.max = intText(saleMax)
                  if (salePeriod !== data.sale_limits.period) input.period = salePeriod
                  if (intText(saleCap) !== data.sale_limits.cap) input.cap = intText(saleCap)
                  if (intText(saleFloor) !== data.sale_limits.floor) input.floor = intText(saleFloor)
                  saveLimits.mutate(input)
                }}
              >
                {saveLimits.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </section>

            <section className="space-y-2 rounded-2xl border border-border p-3">
              <h3 className="text-sm font-semibold">{t('admin.repsBotSettings')}</h3>
              {botExists ? (
                <>
                  <p className="flex flex-wrap items-center gap-2 text-[11px] text-muted-foreground">
                    <span dir="ltr" className="font-mono">
                      @{data.bot_settings.username}
                    </span>
                    {data.bot_settings.webhook_configured ? (
                      <Badge variant="success">{t('admin.repsWebhookConfigured')}</Badge>
                    ) : null}
                  </p>
                  <p className="text-[11px] text-muted-foreground">
                    {t('admin.repsActiveLoginCodes')}: {formatNumber(data.login_codes.active, lang)}
                  </p>
                  <h4 className="text-xs font-semibold">{t('admin.repsBotPrices')}</h4>
                  {(
                    [
                      {
                        groupKey: 'agent.volume',
                        fields: [
                          ['admin-rep-price-volume', 'agent.priceVolume', pricevolume, setPricevolume],
                          ['admin-rep-min-price-volume', 'agent.minPriceVolume', minpricevolume, setMinpricevolume],
                        ],
                      },
                      {
                        groupKey: 'agent.time',
                        fields: [
                          ['admin-rep-price-time', 'agent.priceTime', pricetime, setPricetime],
                          ['admin-rep-min-price-time', 'agent.minPriceTime', minpricetime, setMinpricetime],
                        ],
                      },
                    ] as const
                  ).map((group) => (
                    <div key={group.groupKey} className="space-y-1">
                      <h5 className="text-[11px] font-medium text-muted-foreground">
                        {t(group.groupKey)}
                      </h5>
                      <div className="grid grid-cols-2 gap-2">
                        {group.fields.map(([testId, labelKey, value, setValue]) => (
                          <div key={testId} className="space-y-1">
                            <Label htmlFor={testId}>{t(labelKey)}</Label>
                            <Input
                              id={testId}
                              dir="ltr"
                              inputMode="numeric"
                              value={value}
                              onChange={(event) => setValue(event.target.value)}
                              data-testid={testId}
                            />
                          </div>
                        ))}
                      </div>
                    </div>
                  ))}
                  <h4 className="text-xs font-semibold">{t('admin.repsHiddenPanels')}</h4>
                  <div className="grid grid-cols-2 gap-1">
                    {panelNames.map((name) => (
                      <label key={name} className="flex items-center gap-2 text-[11px]">
                        <input
                          type="checkbox"
                          data-testid={`admin-rep-hidden-${name}`}
                          checked={hiddenPanels.includes(name)}
                          onChange={() => togglePanel(name)}
                        />
                        <span dir="ltr" className="truncate font-mono">
                          {name}
                        </span>
                      </label>
                    ))}
                  </div>
                  <Button
                    className="w-full"
                    data-testid="admin-rep-bot-save"
                    disabled={update.isPending || !botChanged}
                    onClick={saveBot}
                  >
                    {update.isPending ? t('common.loading') : t('common.save')}
                  </Button>
                </>
              ) : (
                <EmptyState title={t('admin.repsNoBot')} />
              )}
              <h4 className="text-xs font-semibold">{t('admin.agentCredentialsTitle')}</h4>
              <AdminAgentCredentials agentId={id} />
            </section>

            <section className="space-y-2 rounded-2xl border border-border p-3">
              <h3 className="text-sm font-semibold">{t('admin.repsRequests')}</h3>
              {data.request ? (
                <div className="space-y-1 rounded-xl bg-muted/50 p-2 text-[11px]">
                  <p className="flex flex-wrap items-center gap-1.5">
                    <Badge variant="muted">{data.request.status}</Badge>
                    <span dir="ltr" className="font-mono">
                      #{data.request.id}
                    </span>
                  </p>
                  <p className="text-muted-foreground">{data.request.description}</p>
                </div>
              ) : (
                <EmptyState title={t('common.empty')} />
              )}
              <div className="space-y-1">
                <Label htmlFor="admin-rep-approve-role">{t('admin.agent')}</Label>
                <select
                  id="admin-rep-approve-role"
                  className={SELECT_CLASS}
                  value={approveRole}
                  onChange={(event) => setApproveRole(event.target.value as 'n' | 'n2')}
                  data-testid="admin-rep-approve-role"
                >
                  <option value="n">{t('admin.depositRole.n')}</option>
                  <option value="n2">{t('admin.depositRole.n2')}</option>
                </select>
              </div>
              {requests.isPending ? (
                <ListSkeleton rows={2} />
              ) : queue.length === 0 ? (
                <EmptyState title={t('common.empty')} />
              ) : (
                <ul className="space-y-2">
                  {queue.map((request) => (
                    <li
                      key={request.id}
                      className="space-y-2 rounded-xl border border-border p-2"
                      data-testid={`admin-rep-request-${request.id}`}
                    >
                      <p className="flex flex-wrap items-center gap-1.5 text-[11px]">
                        <bdi dir="ltr" className="font-mono font-semibold">
                          {request.username || request.id}
                        </bdi>
                        <span dir="ltr" className="text-muted-foreground">
                          #{request.id}
                        </span>
                        <Badge variant="muted">{request.status}</Badge>
                      </p>
                      {request.description ? (
                        <p className="text-[11px] text-muted-foreground">{request.description}</p>
                      ) : null}
                      <div className="flex gap-2">
                        <Button
                          size="sm"
                          className="flex-1"
                          data-testid={`admin-rep-request-${request.id}-approve`}
                          disabled={decide.isPending}
                          onClick={() =>
                            decide.mutate({
                              requestId: request.id,
                              decision: 'accept',
                              type: approveRole,
                            })
                          }
                        >
                          {t('admin.repsApprove')}
                        </Button>
                        <Button
                          size="sm"
                          variant="outline"
                          className="flex-1"
                          data-testid={`admin-rep-request-${request.id}-reject`}
                          disabled={decide.isPending}
                          onClick={() =>
                            decide.mutate({ requestId: request.id, decision: 'reject' })
                          }
                        >
                          {t('admin.repsReject')}
                        </Button>
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </section>

            <section className="space-y-2 rounded-2xl border border-destructive/30 p-3">
              <div className="flex items-center gap-1">
                <h3 className="text-sm font-semibold text-destructive">
                  {t('admin.repsRemoveRole')}
                </h3>
                <HelpMark
                  label={t('help.destructive.roleRemove.title')}
                  title={t('help.destructive.roleRemove.title')}
                >
                  {t('help.destructive.roleRemove.body')}
                </HelpMark>
              </div>
              <p className="text-[11px] leading-6 text-muted-foreground">
                {t('admin.repsRemoveWarning')}
              </p>
              <Input
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                aria-label={t('admin.repsTargetId')}
                placeholder={id}
                value={removeTyped}
                onChange={(event) => setRemoveTyped(event.target.value)}
                data-testid="admin-rep-remove-typed"
              />
              <Button
                variant="destructive"
                className="w-full"
                data-testid="admin-rep-remove-open"
                disabled={removeTyped.trim() !== id}
                onClick={() => setRemoveConfirm(true)}
              >
                {t('admin.repsRemoveRole')}
              </Button>
            </section>
          </div>
        ) : null}
      </Sheet>

      {removeConfirm && data ? (
        <ConfirmSheet
          title={t('admin.repsRemoveRole')}
          description={t('admin.repsRemoveWarning')}
          confirmLabel={t('admin.repsRemoveRole')}
          pending={removeRole.isPending}
          destructive
          onConfirm={() => removeRole.mutate({ target: id, confirm: removeTyped.trim() })}
          onClose={() => setRemoveConfirm(false)}
        />
      ) : null}
    </>
  )
}
