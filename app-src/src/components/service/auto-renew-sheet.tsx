import { useMutation } from '@tanstack/react-query'
import { AlertTriangle, Wallet } from 'lucide-react'
import { useState, type ReactElement } from 'react'

import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, parseIntegerInput } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { clearIdempotencyKey } from '../../lib/idempotency'
import { useAutoRenewPreview, useCustomPrice, usePlans } from '../../lib/queries'
import { autoRenewSetIntent, setAutoRenew } from '../../lib/service-actions'
import type { AutoRenewSpec, AutoRenewState } from '../../lib/types'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { Switch } from '../ui/switch'
import { SummaryRow } from '../buy/summary-row'

interface AutoRenewSheetProps {
  open: boolean
  username: string
  idInvoice: string
  panelId: string
  initial: AutoRenewState
  onClose: () => void
  onSaved: (state: AutoRenewState) => void
}

type SpecTab = 'volume' | 'plans'

/** Retry budgets the backend accepts (auto_extend_set validates 0..2). */
const RETRY_OPTIONS = [0, 1, 2] as const

/** Keeps a stored retry budget inside the 0..2 segmented control. */
function clampRetries(value: number): 0 | 1 | 2 {
  if (value <= 0) return 0
  if (value >= 2) return 2
  return 1
}

/**
 * Three-step auto-renew setup: spec -> policy -> confirm (§B.5).
 *
 * Step 1 picks the spec: volume & days (custom-volume services only) or a plan
 * row. A plan row is a month filter plus a product id - the request always
 * uses months mode, never the product mode, and the backend stores the product
 * spec. Step 2 previews the price through the server (the only place the sale
 * and account discount are computed identically to the cron) and collects the
 * price policy and retry budget. Step 3 summarizes and writes via
 * auto_extend_set. Every error renders inline; only a successful save closes
 * the sheet.
 */
export function AutoRenewSheet({
  open,
  username,
  idInvoice,
  panelId,
  initial,
  onClose,
  onSaved,
}: AutoRenewSheetProps): ReactElement {
  const { t, lang } = useI18n()
  const [step, setStep] = useState<1 | 2 | 3>(1)
  const [tab, setTab] = useState<SpecTab>(
    initial.mode === 'volume_days'
      ? 'volume'
      : initial.mode === 'product'
        ? 'plans'
        : initial.custom_volume
          ? 'volume'
          : 'plans',
  )
  // Prefill from the stored spec only when one is enabled; a fresh setup starts
  // from the DTO defaults instead (R-14 for the price policy).
  const months = initial.mode === 'product' ? (initial.days ?? 0) : 0
  const [volumeInput, setVolumeInput] = useState(
    String(initial.enabled ? (initial.volume_gb ?? 0) : 0),
  )
  const [daysInput, setDaysInput] = useState(String(initial.enabled ? (initial.days ?? 0) : 0))
  const volume = parseIntegerInput(volumeInput) ?? 0
  const days = parseIntegerInput(daysInput) ?? 0
  const [planId, setPlanId] = useState(initial.enabled ? (initial.product_id ?? '') : '')
  const [planMonths, setPlanMonths] = useState(months)
  const [monthFilter, setMonthFilter] = useState(months)
  const [renewAtAnyPrice, setRenewAtAnyPrice] = useState(
    initial.enabled ? initial.renew_at_any_price : true,
  )
  const [retries, setRetries] = useState<0 | 1 | 2>(() =>
    clampRetries(initial.enabled ? initial.retries : initial.default_retries),
  )

  // Both reads are keyed by the public panel id already present in the DTO.
  const customPrice = useCustomPrice(panelId, volume, days)
  const plans = usePlans(panelId, null, null)

  const spec: AutoRenewSpec | null =
    tab === 'volume'
      ? volume > 0 && days > 0
        ? { mode: 'volume_days', volumeGb: volume, days }
        : null
      : planId
        ? { mode: 'months', months: planMonths, productId: planId }
        : null

  // BC16: preview on entering step 2 and on every spec edit (the spec is part
  // of the query key); policy fields are ignored by the preview endpoint.
  const preview = useAutoRenewPreview(username, idInvoice, spec, step === 2)

  const enable = useMutation({
    mutationFn: async () => {
      if (spec === null) throw new Error('A renewal plan is required.')
      return setAutoRenew(username, idInvoice, spec, renewAtAnyPrice, retries)
    },
    onSuccess: (result) => {
      // The server replayed this key for 24h; forgetting it after a delivered
      // write lets the next identical intent perform a real write.
      if (spec !== null) {
        clearIdempotencyKey('auto-renew-set', autoRenewSetIntent(username, idInvoice, spec, renewAtAnyPrice, retries))
      }
      onSaved(result.auto_renew)
      onClose()
    },
  })

  const planList = plans.data ?? []
  const monthOptions = Array.from(new Set(planList.map((plan) => plan.time_days))).sort(
    (a, b) => a - b,
  )
  // A stored-spec prefill is kept only while its chip exists: filtering on a
  // duration the plans tab does not offer would hide every plan and leave no
  // visible chip to clear it.
  const activeMonthFilter = monthFilter > 0 && monthOptions.includes(monthFilter) ? monthFilter : 0
  const visiblePlans =
    activeMonthFilter > 0 ? planList.filter((plan) => plan.time_days === activeMonthFilter) : planList

  const stepLabel =
    step === 1
      ? t('service.autoRenewStepSpec')
      : step === 2
        ? t('service.autoRenewStepPolicy')
        : t('service.autoRenewStepConfirm')

  const previewSpec = preview.data?.spec
  const specLabel = previewSpec?.product_name
    ? previewSpec.product_name
    : previewSpec
      ? `${formatNumber(previewSpec.volume_gb ?? 0, lang)} ${t('plans.gb')} / ${formatNumber(previewSpec.days ?? 0, lang)} ${t('plans.daysUnit')}`
      : t('service.autoRenewCurrentSpec')

  return (
    <Sheet
      open={open}
      onClose={onClose}
      title={t('service.autoRenewSheetTitle')}
      description={`${step}/3 · ${stepLabel}`}
    >
      {step === 1 ? (
        <div className="space-y-4">
          <div
            role="tablist"
            className="grid grid-cols-2 gap-1 rounded-2xl border border-border bg-muted/60 p-1"
          >
            <button
              type="button"
              role="tab"
              aria-selected={tab === 'volume'}
              disabled={!initial.custom_volume}
              onClick={() => setTab('volume')}
              className={
                tab === 'volume'
                  ? 'min-h-11 rounded-xl bg-card px-3 py-2 text-xs font-medium text-foreground shadow-sm disabled:opacity-50'
                  : 'min-h-11 rounded-xl px-3 py-2 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground disabled:opacity-50'
              }
            >
              {t('service.autoRenewTabVolume')}
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={tab === 'plans'}
              onClick={() => setTab('plans')}
              className={
                tab === 'plans'
                  ? 'min-h-11 rounded-xl bg-card px-3 py-2 text-xs font-medium text-foreground shadow-sm'
                  : 'min-h-11 rounded-xl px-3 py-2 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground'
              }
            >
              {t('service.autoRenewTabPlans')}
            </button>
          </div>

          {tab === 'volume' ? (
            <div className="space-y-3">
              <div className="space-y-1.5">
                <Label htmlFor="auto-renew-volume">{t('service.autoRenewVolume')}</Label>
                <Input
                  id="auto-renew-volume"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={volumeInput}
                  onChange={(event) => setVolumeInput(event.target.value)}
                />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="auto-renew-days">{t('service.autoRenewDays')}</Label>
                <Input
                  id="auto-renew-days"
                  dir="ltr"
                  inputMode="numeric"
                  autoComplete="off"
                  value={daysInput}
                  onChange={(event) => setDaysInput(event.target.value)}
                />
              </div>
              {customPrice.data ? (
                <p className="text-[11px] leading-5 text-muted-foreground">
                  {t('service.autoRenewBounds', {
                    traffic_min: customPrice.data.traffic_min,
                    traffic_max: customPrice.data.traffic_max,
                    time_min: customPrice.data.time_min,
                    time_max: customPrice.data.time_max,
                  })}
                </p>
              ) : null}
            </div>
          ) : null}

          {tab === 'plans' ? (
            <div className="space-y-3">
              {monthOptions.length > 0 ? (
                <div className="flex flex-wrap gap-1.5">
                  {monthOptions.map((month) => (
                    <button
                      key={month}
                      type="button"
                      aria-pressed={activeMonthFilter === month}
                      onClick={() => setMonthFilter((current) => (current === month ? 0 : month))}
                      className={
                        activeMonthFilter === month
                          ? 'min-h-11 rounded-full border border-primary/40 bg-primary/5 px-3 text-[11px] font-medium'
                          : 'min-h-11 rounded-full border border-border px-3 text-[11px] font-medium text-muted-foreground transition-colors hover:bg-muted'
                      }
                    >
                      {formatNumber(month, lang)} {t('plans.daysUnit')}
                    </button>
                  ))}
                </div>
              ) : null}

              <div className="space-y-1.5">
                {visiblePlans.map((plan) => (
                  <button
                    key={plan.id}
                    type="button"
                    aria-pressed={planId === plan.id}
                    onClick={() => {
                      setPlanId(plan.id)
                      setPlanMonths(plan.time_days)
                    }}
                    className={
                      planId === plan.id
                        ? 'flex min-h-11 w-full items-center gap-2 rounded-xl border border-primary/40 bg-primary/5 px-3 py-2 text-start text-xs'
                        : 'flex min-h-11 w-full items-center gap-2 rounded-xl border border-border bg-background px-3 py-2 text-start text-xs transition-colors hover:bg-muted'
                    }
                  >
                    <span className="min-w-0 flex-1">
                      <span className="block truncate font-medium">{plan.name}</span>
                      <span className="block text-[11px] text-muted-foreground">
                        {formatNumber(Number(plan.traffic_gb), lang)} {t('plans.gb')} ·{' '}
                        {formatNumber(plan.time_days, lang)} {t('plans.daysUnit')}
                      </span>
                    </span>
                    <Amount value={plan.price} />
                  </button>
                ))}
              </div>
            </div>
          ) : null}

          <div className="flex gap-2">
            <Button variant="outline" className="flex-1" onClick={onClose}>
              {t('service.autoRenewCancel')}
            </Button>
            <Button className="flex-1" disabled={spec === null} onClick={() => setStep(2)}>
              {t('service.autoRenewNext')}
            </Button>
          </div>
        </div>
      ) : null}

      {step === 2 ? (
        <div className="space-y-4">
          <div className="flex items-start justify-between gap-3 rounded-xl bg-muted/60 px-3 py-2">
            <div className="min-w-0">
              <p className="text-sm font-medium">{t('service.autoRenewAnyPrice')}</p>
              <p className="text-[11px] leading-5 text-muted-foreground">
                {t('service.autoRenewAnyPriceHint')}
              </p>
            </div>
            <Switch
              checked={renewAtAnyPrice}
              onCheckedChange={setRenewAtAnyPrice}
              label={t('service.autoRenewAnyPrice')}
            />
          </div>

          <div className="space-y-1.5">
            <p className="text-xs font-medium text-muted-foreground">
              {t('service.autoRenewRetryBudget')}
            </p>
            <div className="grid grid-cols-3 gap-1 rounded-2xl border border-border bg-muted/60 p-1">
              {RETRY_OPTIONS.map((value) => (
                <button
                  key={value}
                  type="button"
                  aria-pressed={retries === value}
                  onClick={() => setRetries(value)}
                  className={
                    retries === value
                      ? 'min-h-11 rounded-xl bg-card px-3 py-2 text-xs font-medium text-foreground shadow-sm'
                      : 'min-h-11 rounded-xl px-3 py-2 text-xs font-medium text-muted-foreground transition-colors hover:text-foreground'
                  }
                >
                  {formatNumber(value, lang)}
                </button>
              ))}
            </div>
          </div>

          {preview.data ? (
            <div className="rounded-2xl border border-border bg-background/60 p-3">
              <SummaryRow label={t('service.autoRenewPriceNow')}>
                <Amount value={preview.data.price} />
              </SummaryRow>
              <SummaryRow label={t('service.autoRenewWallet')}>
                <Amount value={preview.data.balance} />
              </SummaryRow>
            </div>
          ) : null}

          {preview.isError ? (
            <p
              role="alert"
              className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs text-destructive"
            >
              <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
              {apiErrorMessage(preview.error, t)}
            </p>
          ) : null}

          {preview.data?.sufficient === false ? (
            <p className="flex items-center gap-1.5 text-xs text-warning-foreground">
              <Wallet className="size-3.5 shrink-0" aria-hidden />
              {t('service.autoRenewShortWallet')}
            </p>
          ) : null}

          <div className="flex gap-2">
            <Button variant="outline" className="flex-1" onClick={() => setStep(1)}>
              {t('service.autoRenewBack')}
            </Button>
            <Button className="flex-1" onClick={() => setStep(3)}>
              {t('service.autoRenewNext')}
            </Button>
          </div>
        </div>
      ) : null}

      {step === 3 ? (
        <div className="space-y-4">
          <div className="rounded-2xl border border-border bg-background/60 p-3">
            <SummaryRow label={t('service.autoRenewConfirmLine')}>
              <span className="inline-flex items-center gap-1">
                <span className="truncate">{specLabel}</span>
                {preview.data ? <Amount value={preview.data.price} /> : null}
              </span>
            </SummaryRow>
            <SummaryRow label={t('service.autoRenewPolicyLine')}>
              {renewAtAnyPrice
                ? t('service.autoRenewAnyPrice')
                : t('service.autoRenewAnyPriceHint')}
            </SummaryRow>
            <SummaryRow label={t('service.autoRenewRetriesLine')}>
              {formatNumber(retries, lang)}
            </SummaryRow>
          </div>

          <p className="text-[11px] leading-5 text-muted-foreground">
            {t('service.autoRenewChargeNote')}
          </p>

          {enable.isError ? (
            <p
              role="alert"
              className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs text-destructive"
            >
              <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
              {apiErrorMessage(enable.error, t)}
            </p>
          ) : null}

          <div className="flex gap-2">
            <Button
              variant="outline"
              className="flex-1"
              onClick={onClose}
              disabled={enable.isPending}
            >
              {t('service.autoRenewCancel')}
            </Button>
            <Button className="flex-1" onClick={() => enable.mutate()} disabled={enable.isPending}>
              {t('service.autoRenewEnable')}
            </Button>
          </div>
        </div>
      ) : null}
    </Sheet>
  )
}
