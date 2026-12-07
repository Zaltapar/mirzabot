import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Coins, Tag } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import {
  agentErrorMessage,
  isValidAgentName,
  parsePriceInput,
  saveAgentNaming,
  saveAgentPrices,
} from '../../lib/agent'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n } from '../../lib/i18n'
import { queryKeys, useAgentNaming, useAgentPrices } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AgentPrices } from '../../lib/types'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Skeleton } from '../ui/skeleton'
import { ErrorState } from '../ui/state'
import { AgentSection } from './shared'

interface PriceForm {
  pricevolume: string
  pricetime: string
  minpricevolume: string
  minpricetime: string
}

const EMPTY_PRICE_FORM: PriceForm = {
  pricevolume: '',
  pricetime: '',
  minpricevolume: '',
  minpricetime: '',
}

function PriceField({
  id,
  label,
  value,
  onChange,
}: {
  id: string
  label: string
  value: string
  onChange: (value: string) => void
}) {
  return (
    <div className="space-y-1">
      <Label htmlFor={id}>{label}</Label>
      <Input
        id={id}
        inputMode="numeric"
        autoComplete="off"
        value={value}
        onChange={(event) => onChange(event.target.value)}
      />
    </div>
  )
}

export function AgentSettingsTab() {
  const { t } = useI18n()
  const queryClient = useQueryClient()

  // ---- Naming prefix ------------------------------------------------------
  const naming = useAgentNaming(true)
  const [name, setName] = useState('')

  const storedName = naming.data?.name ?? ''
  const currentName = storedName.toLowerCase() !== 'none' ? storedName : ''
  useEffect(() => {
    if (naming.data) setName(currentName)
  }, [naming.data, currentName])

  const nameValid = isValidAgentName(name)
  const nameChanged = name.trim() !== currentName

  const saveNaming = useMutation({
    mutationFn: () => saveAgentNaming(name),
    onSuccess: (result) => {
      haptic.notification('success')
      toast.success(t('agent.namingSaved'))
      setName(result.name)
      void queryClient.invalidateQueries({ queryKey: queryKeys.agentNaming })
      void queryClient.invalidateQueries({ queryKey: queryKeys.agentOverview })
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(agentErrorMessage(error, t))
    },
  })

  // ---- Base prices --------------------------------------------------------
  const prices = useAgentPrices(true)
  const [form, setForm] = useState<PriceForm>(EMPTY_PRICE_FORM)

  useEffect(() => {
    if (!prices.data) return
    setForm({
      pricevolume: String(prices.data.pricevolume ?? ''),
      pricetime: String(prices.data.pricetime ?? ''),
      minpricevolume: String(prices.data.minpricevolume ?? ''),
      minpricetime: String(prices.data.minpricetime ?? ''),
    })
  }, [prices.data])

  const parsed = {
    pricevolume: parsePriceInput(form.pricevolume),
    pricetime: parsePriceInput(form.pricetime),
    minpricevolume: parsePriceInput(form.minpricevolume),
    minpricetime: parsePriceInput(form.minpricetime),
  }
  const pairs = [
    { price: parsed.pricevolume, min: parsed.minpricevolume },
    { price: parsed.pricetime, min: parsed.minpricetime },
  ]
  const isFilled = (value: number | null): value is number => value !== null
  const pricesComplete = pairs.every(({ price, min }) => isFilled(price) && isFilled(min))
  const pricesOrdered =
    pricesComplete && pairs.every(({ price, min }) => (min ?? 0) <= (price ?? 0))
  const pricesValid = pricesComplete && pricesOrdered

  const savePrices = useMutation({
    mutationFn: (values: AgentPrices) => saveAgentPrices(values),
    onSuccess: (saved) => {
      haptic.notification('success')
      toast.success(t('agent.pricesSaved'))
      setForm({
        pricevolume: String(saved.pricevolume),
        pricetime: String(saved.pricetime),
        minpricevolume: String(saved.minpricevolume),
        minpricetime: String(saved.minpricetime),
      })
      void queryClient.invalidateQueries({ queryKey: queryKeys.agentPrices })
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(agentErrorMessage(error, t))
    },
  })

  const submitPrices = () => {
    if (!pricesValid) return
    savePrices.mutate({
      pricevolume: parsed.pricevolume ?? 0,
      pricetime: parsed.pricetime ?? 0,
      minpricevolume: parsed.minpricevolume ?? 0,
      minpricetime: parsed.minpricetime ?? 0,
    })
  }

  const setField = (key: keyof PriceForm, value: string) => {
    setForm((previous) => ({ ...previous, [key]: value }))
  }

  return (
    <div className="space-y-3">
      <AgentSection title={t('agent.naming')} icon={Tag}>
        {naming.isPending ? (
          <div className="space-y-2">
            <Skeleton className="h-4 w-3/4" />
            <Skeleton className="h-10 w-full rounded-xl" />
            <Skeleton className="h-8 w-full rounded-xl" />
          </div>
        ) : naming.isError ? (
          <ErrorState
            message={apiErrorMessage(naming.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void naming.refetch()}
          />
        ) : (
          <>
            <p className="text-[11px] leading-5 text-muted-foreground">
              {t('agent.namingDesc')}
            </p>
            <Input
              id="agent-naming"
              dir="ltr"
              className="mt-2 font-mono"
              autoComplete="off"
              value={name}
              onChange={(event) => setName(event.target.value)}
              placeholder={t('agent.namingPlaceholder')}
            />
            <p
              className={
                nameValid || !name
                  ? 'mt-1 text-[10px] leading-5 text-muted-foreground'
                  : 'mt-1 text-[10px] leading-5 text-destructive'
              }
            >
              {nameValid || !name ? t('agent.namingHint') : t('agent.namingInvalid')}
            </p>
            <Button
              className="mt-2 w-full"
              size="sm"
              disabled={!nameValid || !nameChanged || saveNaming.isPending}
              onClick={() => saveNaming.mutate()}
            >
              {saveNaming.isPending ? t('common.loading') : t('agent.saveNaming')}
            </Button>
          </>
        )}
      </AgentSection>

      <AgentSection title={t('agent.prices')} icon={Coins}>
        {prices.isPending ? (
          <div className="grid grid-cols-2 gap-2">
            {Array.from({ length: 4 }, (_, index) => (
              <Skeleton key={index} className="h-14 rounded-xl" />
            ))}
          </div>
        ) : prices.isError ? (
          <ErrorState
            message={apiErrorMessage(prices.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void prices.refetch()}
          />
        ) : (
          <>
            <p className="text-[11px] leading-5 text-muted-foreground">
              {t('agent.pricesDesc')}
            </p>
            <div className="mt-2 grid grid-cols-2 gap-2">
              <p className="col-span-2 text-[11px] font-medium">{t('agent.volume')}</p>
              <PriceField
                id="agent-price-volume"
                label={t('agent.priceVolume')}
                value={form.pricevolume}
                onChange={(value) => setField('pricevolume', value)}
              />
              <PriceField
                id="agent-min-price-volume"
                label={t('agent.minPriceVolume')}
                value={form.minpricevolume}
                onChange={(value) => setField('minpricevolume', value)}
              />
              <p className="col-span-2 mt-1 text-[11px] font-medium">{t('agent.time')}</p>
              <PriceField
                id="agent-price-time"
                label={t('agent.priceTime')}
                value={form.pricetime}
                onChange={(value) => setField('pricetime', value)}
              />
              <PriceField
                id="agent-min-price-time"
                label={t('agent.minPriceTime')}
                value={form.minpricetime}
                onChange={(value) => setField('minpricetime', value)}
              />
            </div>
            {!pricesComplete ? (
              <p className="mt-2 text-[10px] leading-5 text-destructive">
                {t('agent.priceInvalid')}
              </p>
            ) : !pricesOrdered ? (
              <p className="mt-2 text-[10px] leading-5 text-destructive">
                {t('agent.priceBelowMin')}
              </p>
            ) : null}
            <Button
              className="mt-2 w-full"
              size="sm"
              disabled={!pricesValid || savePrices.isPending}
              onClick={submitPrices}
            >
              {savePrices.isPending ? t('common.loading') : t('agent.savePrices')}
            </Button>
          </>
        )}
      </AgentSection>
    </div>
  )
}
