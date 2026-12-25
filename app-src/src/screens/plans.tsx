import {
  CalendarClock,
  ChevronRight,
  Globe2,
  Layers,
  PackageOpen,
  RefreshCw,
  SlidersHorizontal,
} from 'lucide-react'
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { useSearchParams } from 'react-router'

import { CheckoutSheet, type CheckoutItem } from '../components/buy/checkout-sheet'
import { BrowserLogin } from '../components/layout/browser-login'
import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { Amount } from '../components/ui/amount'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '../components/ui/card'
import { Input, Label } from '../components/ui/input'
import { Skeleton } from '../components/ui/skeleton'
import { EmptyState, ErrorState, ListSkeleton } from '../components/ui/state'
import { cn } from '../lib/cn'
import { apiErrorMessage } from '../lib/error-message'
import { formatNumber, parseAmount } from '../lib/format'
import { useI18n } from '../lib/i18n'
import { durationLabel, trafficLabel } from '../lib/plan-text'
import {
  useCategories,
  useCountries,
  useCustomPrice,
  usePlans,
  useTimeRanges,
} from '../lib/queries'
import { useSession } from '../lib/session'
import { haptic } from '../lib/telegram'
import type { Category, Country, CustomPrice, Plan, TimeRange } from '../lib/types'

function Chip({
  active,
  onClick,
  children,
}: {
  active: boolean
  onClick: () => void
  children: ReactNode
}) {
  return (
    <button
      type="button"
      aria-pressed={active}
      onClick={onClick}
      className={cn(
        'rounded-full border px-3 min-h-11 py-2.5 text-xs font-medium transition-colors',
        active
          ? 'border-primary bg-primary text-primary-foreground'
          : 'border-border bg-card text-foreground hover:bg-muted',
      )}
    >
      {children}
    </button>
  )
}

function FilterSection({
  title,
  icon: Icon,
  children,
}: {
  title: string
  icon: typeof Layers
  children: ReactNode
}) {
  return (
    <section className="space-y-2">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Icon className="size-4 text-brand" aria-hidden />
        {title}
      </h2>
      <div className="flex flex-wrap gap-2">{children}</div>
    </section>
  )
}

function PlanCard({ plan, onSelect }: { plan: Plan; onSelect: (plan: Plan) => void }) {
  const { t, lang } = useI18n()
  return (
    <button
      type="button"
      onClick={() => onSelect(plan)}
      className="w-full rounded-2xl border border-border bg-card p-4 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
    >
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0 flex-1">
          <p className="truncate text-sm font-semibold">{plan.name}</p>
          {plan.description ? (
            <p className="mt-1 line-clamp-2 text-xs leading-5 text-muted-foreground">
              {plan.description}
            </p>
          ) : null}
          <div className="mt-2 flex flex-wrap gap-1.5">
            <Badge variant="muted">
              <PackageOpen className="size-3" aria-hidden />
              {trafficLabel(plan.traffic_gb, t, lang)}
            </Badge>
            <Badge variant="muted">
              <CalendarClock className="size-3" aria-hidden />
              {durationLabel(plan.time_days, t, lang)}
            </Badge>
          </div>
        </div>
        <div className="shrink-0 text-end">
          <p className="text-sm font-bold">
            <Amount value={plan.price} showUnit={false} />
          </p>
          <p className="text-[10px] text-muted-foreground">{t('common.toman')}</p>
        </div>
      </div>
    </button>
  )
}

function defaultTraffic(bounds: CustomPrice): number {
  if (bounds.traffic_min > 0) return bounds.traffic_min
  return bounds.traffic_max > 0 ? Math.min(10, bounds.traffic_max) : 10
}

function defaultDays(bounds: CustomPrice): number {
  if (bounds.time_min > 0) return bounds.time_min
  return bounds.time_max > 0 ? Math.min(30, bounds.time_max) : 30
}

interface CustomSelection {
  trafficGb: number
  timeDays: number
  price: number
}

function CustomPlanForm({
  country,
  onContinue,
}: {
  country: Country
  onContinue: (selection: CustomSelection) => void
}) {
  const { t, lang } = useI18n()
  const [trafficInput, setTrafficInput] = useState('')
  const [daysInput, setDaysInput] = useState('')
  const [debounced, setDebounced] = useState({ traffic: 0, days: 0 })
  const [bounds, setBounds] = useState<CustomPrice | null>(null)

  const traffic = parseAmount(trafficInput)
  const days = parseAmount(daysInput)

  useEffect(() => {
    const timer = window.setTimeout(() => setDebounced({ traffic, days }), 350)
    return () => window.clearTimeout(timer)
  }, [traffic, days])

  const priceQuery = useCustomPrice(country.id, debounced.traffic, debounced.days)

  useEffect(() => {
    if (priceQuery.data) setBounds(priceQuery.data)
  }, [priceQuery.data])

  // Seed the inputs once from the first bounds response (0/0 is a valid probe).
  // A later clear must stay empty so the user can type a new value.
  const seeded = useRef(false)
  useEffect(() => {
    if (!bounds || seeded.current) return
    seeded.current = true
    setTrafficInput((value) => (value === '' ? String(defaultTraffic(bounds)) : value))
    setDaysInput((value) => (value === '' ? String(defaultDays(bounds)) : value))
  }, [bounds])

  const trafficValid =
    bounds !== null &&
    traffic >= bounds.traffic_min &&
    (bounds.traffic_max <= 0 || traffic <= bounds.traffic_max)
  const daysValid =
    bounds !== null && days >= bounds.time_min && (bounds.time_max <= 0 || days <= bounds.time_max)
  const valuesMatch = debounced.traffic === traffic && debounced.days === days
  const price = bounds?.price
  const canContinue =
    bounds !== null &&
    price !== false &&
    Number(price) > 0 &&
    trafficValid &&
    daysValid &&
    valuesMatch &&
    !priceQuery.isFetching &&
    !priceQuery.isError

  return (
    <Card>
      <CardHeader className="pb-2">
        <CardTitle className="flex items-center gap-2 text-sm">
          <SlidersHorizontal className="size-4 text-brand" aria-hidden />
          {t('plans.custom')}
        </CardTitle>
        <p className="text-xs text-muted-foreground">{t('plans.customDesc')}</p>
      </CardHeader>
      <CardContent className="space-y-3">
        <div className="grid grid-cols-2 gap-2">
          <div className="space-y-1">
            <Label htmlFor="custom-traffic">{t('plans.trafficGb')}</Label>
            <Input
              id="custom-traffic"
              dir="ltr"
              inputMode="numeric"
              value={trafficInput}
              onChange={(event) => setTrafficInput(event.target.value)}
            />
          </div>
          <div className="space-y-1">
            <Label htmlFor="custom-days">{t('plans.days')}</Label>
            <Input
              id="custom-days"
              dir="ltr"
              inputMode="numeric"
              value={daysInput}
              onChange={(event) => setDaysInput(event.target.value)}
            />
          </div>
        </div>

        {bounds ? (
          <div className="flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
            <span>
              {bounds.traffic_max > 0
                ? t('plans.trafficRange', {
                    min: formatNumber(bounds.traffic_min, lang),
                    max: formatNumber(bounds.traffic_max, lang),
                  })
                : t('plans.trafficMinOnly', { min: formatNumber(bounds.traffic_min, lang) })}
            </span>
            <span>
              {bounds.time_max > 0
                ? t('plans.timeRange', {
                    min: formatNumber(bounds.time_min, lang),
                    max: formatNumber(bounds.time_max, lang),
                  })
                : t('plans.timeMinOnly', { min: formatNumber(bounds.time_min, lang) })}
            </span>
          </div>
        ) : (
          <Skeleton className="h-3 w-48" />
        )}

        <div className="flex items-center justify-between gap-3 rounded-xl bg-muted/60 px-3 py-2">
          <span className="shrink-0 text-xs text-muted-foreground">{t('plans.priceEstimate')}</span>
          {priceQuery.isError ? (
            <span className="min-w-0 text-end text-xs font-medium text-destructive">
              {apiErrorMessage(priceQuery.error, t)}
            </span>
          ) : price === false ? (
            <span className="text-xs font-medium text-destructive">{t('plans.customUnavailable')}</span>
          ) : price !== undefined ? (
            <span className={cn(priceQuery.isFetching && 'opacity-60')}>
              <Amount value={Number(price)} />
            </span>
          ) : (
            <Skeleton className="h-4 w-20" />
          )}
        </div>

        {/* custom_price is computed before the account discount, which the
            purchase/renew handler applies to the charge. */}
        <p className="text-[10px] leading-4 text-muted-foreground">{t('plans.discountAtPayment')}</p>

        <Button
          className="w-full"
          disabled={!canContinue}
          onClick={() => {
            if (!canContinue) return
            onContinue({ trafficGb: traffic, timeDays: days, price: Number(price) })
          }}
        >
          {t('plans.continue')}
        </Button>
      </CardContent>
    </Card>
  )
}

export function PlansScreen() {
  const { t } = useI18n()
  const session = useSession()
  const ready = session.status === 'ready'
  // Browser guests browse the public catalog; purchasing still needs a login.
  const guest = session.mode === 'browser' && session.status === 'guest'
  const catalogReady = ready || guest
  const [searchParams, setSearchParams] = useSearchParams()
  const renewUsername = (searchParams.get('renew') ?? '').trim()
  const renewLabel = (searchParams.get('renewLabel') ?? '').trim() || renewUsername

  const countries = useCountries(catalogReady)
  const [country, setCountry] = useState<Country | null>(null)
  const [categoryId, setCategoryId] = useState<string | number | null>(null)
  const [duration, setDuration] = useState<TimeRange | null>(null)
  const [customOpen, setCustomOpen] = useState(false)
  const [checkout, setCheckout] = useState<CheckoutItem | null>(null)
  const [loginOpen, setLoginOpen] = useState(false)

  const categories = useCategories(catalogReady && country ? country.id : null)
  const timeRanges = useTimeRanges(catalogReady && country ? country.id : null)
  const plans = usePlans(catalogReady && country ? country.id : null, categoryId, duration?.day ?? null)

  const products = useMemo(() => {
    const list = plans.data ?? []
    // The handler ignores time_range_day=0 ("by volume"), so filter it here.
    if (duration && duration.day === 0) return list.filter((plan) => Number(plan.time_days) === 0)
    return list
  }, [plans.data, duration])

  const selectCountry = (next: Country) => {
    haptic.selection()
    setCountry(next)
    setCategoryId(null)
    setDuration(null)
    setCustomOpen(false)
  }

  const openProduct = (plan: Plan) => {
    if (!country) return
    haptic.selection()
    // Guest purchase surfaces the login wall instead of opening the sheet —
    // no purchase request is ever sent without a session.
    if (guest) {
      setLoginOpen(true)
      return
    }
    setCheckout({
      country,
      product: plan,
      price: Number(plan.price),
      title: plan.name,
      trafficGb: Number(plan.traffic_gb),
      timeDays: Number(plan.time_days),
      renewUsername: renewUsername || undefined,
      renewLabel: renewUsername ? (renewLabel || renewUsername) : undefined,
    })
  }

  const openCustom = (selection: CustomSelection) => {
    if (!country) return
    haptic.selection()
    if (guest) {
      setLoginOpen(true)
      return
    }
    setCheckout({
      country,
      custom: { trafficGb: selection.trafficGb, timeDays: selection.timeDays },
      price: selection.price,
      title: t('plans.custom'),
      trafficGb: selection.trafficGb,
      timeDays: selection.timeDays,
      renewUsername: renewUsername || undefined,
      renewLabel: renewUsername ? (renewLabel || renewUsername) : undefined,
    })
  }

  return (
    <Page title={t('plans.title')} subtitle={t('plans.subtitle')}>
      {renewUsername ? (
        <div className="mb-3 rounded-2xl border border-brand/30 bg-brand-tint p-3">
          <p className="flex items-center gap-2 text-sm font-semibold">
            <RefreshCw className="size-4 shrink-0 text-brand" aria-hidden />
            {t('plans.renewBanner', { username: renewLabel })}
          </p>
          <p className="mt-1 text-[11px] leading-5 text-muted-foreground">
            {t('plans.renewHint')}
          </p>
          <div className="mt-1 flex items-center justify-between gap-2">
            <span className="text-[10px] text-muted-foreground">{t('plans.renewPanel')}</span>
            <Button
              variant="ghost"
              size="sm"
              onClick={() => setSearchParams({}, { replace: true })}
            >
              {t('plans.renewCancel')}
            </Button>
          </div>
        </div>
      ) : null}

      {guest && !loginOpen ? (
        <div className="mb-3">
          <BrowserLogin variant="cta" />
        </div>
      ) : null}

      {!catalogReady ? (
        <SessionNotice rows={3} icon={Globe2} />
      ) : !country ? (
        countries.isPending ? (
          <ListSkeleton rows={4} />
        ) : countries.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(countries.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void countries.refetch()}
          />
        ) : (countries.data ?? []).length === 0 ? (
          <EmptyState
            icon={Globe2}
            title={t('plans.noCountries')}
            description={t('plans.noCountriesDesc')}
          />
        ) : (
          <div className="space-y-3">
            <div>
              <p className="text-sm font-semibold">{t('plans.chooseCountry')}</p>
              <p className="mt-0.5 text-xs text-muted-foreground">{t('plans.chooseCountryDesc')}</p>
            </div>
            <div className="grid gap-2">
              {(countries.data ?? []).map((item) => (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => selectCountry(item)}
                  className="flex items-center justify-between gap-3 rounded-2xl border border-border bg-card p-4 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                >
                  <span className="flex min-w-0 items-center gap-2 text-sm font-medium">
                    <Globe2 className="size-4 shrink-0 text-brand" aria-hidden />
                    <span className="truncate">{item.name}</span>
                  </span>
                  <ChevronRight className="size-4 shrink-0 text-muted-foreground rtl:rotate-180" aria-hidden />
                </button>
              ))}
            </div>
          </div>
        )
      ) : (
        <div className="space-y-5">
          <button
            type="button"
            onClick={() => {
              haptic.selection()
              setCountry(null)
            }}
            className="flex w-full items-center gap-2 rounded-xl border border-border bg-card px-3 py-2 text-sm"
          >
            <Globe2 className="size-4 shrink-0 text-brand" aria-hidden />
            <span className="min-w-0 flex-1 truncate text-start font-medium">{country.name}</span>
            <span className="text-[11px] text-muted-foreground">{t('plans.change')}</span>
          </button>

          {categories.isPending ? (
            <div className="flex gap-2">
              <Skeleton className="h-11 w-16 rounded-full" />
              <Skeleton className="h-11 w-20 rounded-full" />
              <Skeleton className="h-11 w-14 rounded-full" />
            </div>
          ) : categories.isError ? (
            <p className="flex items-center gap-2 text-[11px] text-destructive">
              {apiErrorMessage(categories.error, t)}
              <Button variant="ghost" size="sm" onClick={() => void categories.refetch()}>
                {t('common.retry')}
              </Button>
            </p>
          ) : (categories.data ?? []).length > 0 ? (
            <FilterSection title={t('plans.category')} icon={Layers}>
              <Chip
                active={categoryId === null}
                onClick={() => {
                  haptic.selection()
                  setCategoryId(null)
                }}
              >
                {t('plans.all')}
              </Chip>
              {(categories.data ?? []).map((category: Category) => (
                <Chip
                  key={category.id}
                  active={categoryId === category.id}
                  onClick={() => {
                    haptic.selection()
                    setCategoryId(category.id)
                  }}
                >
                  {category.name}
                </Chip>
              ))}
            </FilterSection>
          ) : null}

          {timeRanges.isPending ? (
            <div className="flex gap-2">
              <Skeleton className="h-11 w-16 rounded-full" />
              <Skeleton className="h-11 w-20 rounded-full" />
            </div>
          ) : timeRanges.isError ? (
            <p className="flex items-center gap-2 text-[11px] text-destructive">
              {apiErrorMessage(timeRanges.error, t)}
              <Button variant="ghost" size="sm" onClick={() => void timeRanges.refetch()}>
                {t('common.retry')}
              </Button>
            </p>
          ) : (timeRanges.data ?? []).length > 0 ? (
            <FilterSection title={t('plans.duration')} icon={CalendarClock}>
              <Chip
                active={duration === null}
                onClick={() => {
                  haptic.selection()
                  setDuration(null)
                }}
              >
                {t('plans.all')}
              </Chip>
              {(timeRanges.data ?? []).map((range) => (
                <Chip
                  key={`${range.day}-${range.name}`}
                  active={duration?.day === range.day}
                  onClick={() => {
                    haptic.selection()
                    setDuration(range)
                  }}
                >
                  {range.name}
                </Chip>
              ))}
            </FilterSection>
          ) : null}

          {country.is_custom ? (
            customOpen ? (
              <CustomPlanForm country={country} onContinue={openCustom} />
            ) : (
              <button
                type="button"
                onClick={() => {
                  haptic.selection()
                  setCustomOpen(true)
                }}
                className="flex w-full items-center justify-between gap-3 rounded-2xl border border-dashed border-brand/50 bg-brand-tint p-4 text-start transition-colors hover:bg-brand/10"
              >
                <span className="flex min-w-0 items-center gap-2">
                  <SlidersHorizontal className="size-4 shrink-0 text-brand" aria-hidden />
                  <span className="min-w-0">
                    <span className="block text-sm font-medium">{t('plans.custom')}</span>
                    <span className="block truncate text-[11px] text-muted-foreground">
                      {t('plans.customDesc')}
                    </span>
                  </span>
                </span>
                <ChevronRight className="size-4 shrink-0 text-brand rtl:rotate-180" aria-hidden />
              </button>
            )
          ) : null}

          <section className="space-y-2">
            <div className="flex items-center justify-between gap-2">
              <h2 className="text-sm font-semibold">{t('plans.products')}</h2>
              {plans.isFetching && !plans.isPending ? (
                <RefreshCw className="size-3.5 animate-spin text-muted-foreground" aria-hidden />
              ) : null}
            </div>

            {plans.isPending ? (
              <ListSkeleton rows={3} />
            ) : plans.isError ? (
              <ErrorState
                title={t('errors.title')}
                message={apiErrorMessage(plans.error, t)}
                retryLabel={t('common.retry')}
                onRetry={() => void plans.refetch()}
              />
            ) : products.length === 0 ? (
              <EmptyState
                icon={PackageOpen}
                title={t('plans.noProducts')}
                description={t('plans.noProductsDesc')}
                action={
                  categoryId !== null || duration !== null ? (
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => {
                        setCategoryId(null)
                        setDuration(null)
                      }}
                    >
                      {t('plans.clearFilters')}
                    </Button>
                  ) : undefined
                }
              />
            ) : (
              <div className="space-y-2">
                {products.map((plan) => (
                  <PlanCard key={plan.id} plan={plan} onSelect={openProduct} />
                ))}
              </div>
            )}
          </section>

          <p className="text-center text-[11px] text-muted-foreground">
            {t('plans.pricesNote', { unit: t('common.toman') })}
          </p>
        </div>
      )}

      {checkout && ready ? (
        <CheckoutSheet
          item={checkout}
          onClose={() => {
            setCheckout(null)
          }}
        />
      ) : null}

      {loginOpen && guest ? (
        <BrowserLogin
          variant="wall"
          onClose={() => {
            setLoginOpen(false)
          }}
        />
      ) : null}
    </Page>
  )
}
