import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Gift } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminRewardsSettingsSet } from '../../lib/admin-actions'
import { cn } from '../../lib/cn'
import { apiErrorMessage } from '../../lib/error-message'
import { parseIntegerInput } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { useAdminRewardsSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminRewardsSettingKey } from '../../lib/types'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

/** Largest integer the rewards settings endpoints accept. */
const MAX_REWARD_AMOUNT = 2147483647

/** Server-side character caps for the affiliate banner fields. */
const BANNER_MEDIA_MAX = 300
const BANNER_TEXT_MAX = 1024

/** Label for every allow-listed rewards key; each value is a literal i18n key. */
const REWARD_LABELS: Record<AdminRewardsSettingKey, TranslationKey> = {
  lottery_enabled: 'admin.rewards.lottery_enabled',
  lottery_agent_enabled: 'admin.rewards.lottery_agent_enabled',
  lottery_prize_one: 'admin.rewards.lottery_prize_one',
  lottery_prize_two: 'admin.rewards.lottery_prize_two',
  lottery_prize_three: 'admin.rewards.lottery_prize_three',
  wheel_first_purchase_enabled: 'admin.rewards.wheel_first_purchase_enabled',
  wheel_agent_enabled: 'admin.rewards.wheel_agent_enabled',
  wheel_dice_enabled: 'admin.rewards.wheel_dice_enabled',
  wheel_prize: 'admin.rewards.wheel_prize',
  affiliate_commission_enabled: 'admin.rewards.affiliate_commission_enabled',
  affiliate_first_buy_enabled: 'admin.rewards.affiliate_first_buy_enabled',
  affiliate_start_gift_enabled: 'admin.rewards.affiliate_start_gift_enabled',
  affiliate_commission_percent: 'admin.rewards.affiliate_commission_percent',
  affiliate_start_gift_amount: 'admin.rewards.affiliate_start_gift_amount',
  affiliate_referral_enabled: 'admin.rewards.affiliate_referral_enabled',
  affiliate_referral_threshold: 'admin.rewards.affiliate_referral_threshold',
  affiliate_referral_volume: 'admin.rewards.affiliate_referral_volume',
  affiliate_referral_time: 'admin.rewards.affiliate_referral_time',
  affiliate_banner_media: 'admin.rewards.affiliate_banner_media',
  affiliate_banner_text: 'admin.rewards.affiliate_banner_text',
}

// Explicit allow-lists, in display order. `satisfies` keeps each entry a
// literal key so `data[itemKey]` stays precisely typed per control kind.
const LOTTERY_TOGGLES = [
  'lottery_enabled',
  'lottery_agent_enabled',
] as const satisfies readonly AdminRewardsSettingKey[]
const LOTTERY_NUMBERS = [
  'lottery_prize_one',
  'lottery_prize_two',
  'lottery_prize_three',
] as const satisfies readonly AdminRewardsSettingKey[]
const WHEEL_TOGGLES = [
  'wheel_first_purchase_enabled',
  'wheel_agent_enabled',
  'wheel_dice_enabled',
] as const satisfies readonly AdminRewardsSettingKey[]
const WHEEL_NUMBERS = ['wheel_prize'] as const satisfies readonly AdminRewardsSettingKey[]
const AFFILIATE_TOGGLES = [
  'affiliate_commission_enabled',
  'affiliate_first_buy_enabled',
  'affiliate_start_gift_enabled',
  'affiliate_referral_enabled',
] as const satisfies readonly AdminRewardsSettingKey[]
const AFFILIATE_NUMBERS = [
  'affiliate_commission_percent',
  'affiliate_start_gift_amount',
  'affiliate_referral_threshold',
  'affiliate_referral_volume',
  'affiliate_referral_time',
] as const satisfies readonly AdminRewardsSettingKey[]
const AFFILIATE_TEXTS = [
  'affiliate_banner_media',
  'affiliate_banner_text',
] as const satisfies readonly AdminRewardsSettingKey[]

/**
 * One rewards switch owning its own mutation observer, pending flag and
 * inline error, so concurrent toggles never overwrite each other and a failed
 * write keeps its message beside the affected row.
 */
function RewardToggle({ itemKey, checked }: { itemKey: AdminRewardsSettingKey; checked: boolean }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [toggleError, setToggleError] = useState('')

  const saveSetting = useMutation({
    mutationFn: (enabled: boolean) => adminRewardsSettingsSet(itemKey, enabled),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setToggleError('')
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setToggleError(message)
      haptic.notification('error')
      toast.error(message)
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
  })

  const pending = saveSetting.isPending
  const label = t(REWARD_LABELS[itemKey])

  return (
    <li className="flex flex-col gap-1 py-2">
      <div className="flex items-center justify-between gap-3">
        <span className="min-w-0 flex-1 text-xs">{label}</span>
        <button
          type="button"
          role="switch"
          aria-checked={checked}
          aria-label={label}
          aria-busy={pending || undefined}
          data-testid={`admin-rewards-toggle-${itemKey}`}
          disabled={pending}
          onClick={() => {
            haptic.selection()
            setToggleError('')
            saveSetting.mutate(!checked)
          }}
          className="inline-flex min-h-11 shrink-0 items-center disabled:opacity-50"
        >
          <span
            className={cn(
              'relative h-7 w-12 shrink-0 rounded-full transition-colors',
              checked ? 'bg-primary' : 'bg-muted',
            )}
          >
            <span
              className={cn(
                'absolute top-1/2 size-6 -translate-y-1/2 rounded-full shadow transition-all',
                pending && 'animate-pulse',
                checked
                  ? 'bg-primary-foreground start-[calc(100%-1.75rem)]'
                  : 'bg-white start-1',
              )}
            />
          </span>
        </button>
      </div>
      {toggleError ? (
        <p role="alert" className="text-[11px] text-destructive">
          {toggleError}
        </p>
      ) : null}
    </li>
  )
}

/**
 * One integer rewards field. The input mirrors the server value and is
 * validated as an integer inside the field's bounds before the mutation runs;
 * the percent field is capped at 100, every other amount at the int32 limit.
 */
function RewardNumberForm({ itemKey, value }: { itemKey: AdminRewardsSettingKey; value: number }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [numberInput, setNumberInput] = useState(String(value))
  const [numberError, setNumberError] = useState('')

  useEffect(() => {
    setNumberInput(String(value))
  }, [value])

  const max = itemKey === 'affiliate_commission_percent' ? 100 : MAX_REWARD_AMOUNT

  const saveNumber = useMutation({
    mutationFn: (next: number) => adminRewardsSettingsSet(itemKey, next),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setNumberError('')
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setNumberError(message)
      haptic.notification('error')
      toast.error(message)
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
  })

  const submitNumber = () => {
    const parsed = parseIntegerInput(numberInput)
    if (parsed === null || parsed < 0 || parsed > max) {
      setNumberError(t('admin.invalidNumber'))
      return
    }
    setNumberError('')
    saveNumber.mutate(parsed)
  }

  return (
    <div className="space-y-1">
      <Label htmlFor={`admin-rewards-${itemKey}`}>{t(REWARD_LABELS[itemKey])}</Label>
      <Input
        id={`admin-rewards-${itemKey}`}
        inputMode="numeric"
        dir="ltr"
        autoComplete="off"
        value={numberInput}
        onChange={(event) => {
          setNumberInput(event.target.value)
          setNumberError('')
        }}
      />
      {numberError ? (
        <p role="alert" className="text-[11px] text-destructive">
          {numberError}
        </p>
      ) : null}
      <Button
        size="sm"
        data-testid={`admin-rewards-save-${itemKey}`}
        disabled={saveNumber.isPending}
        onClick={submitNumber}
      >
        {saveNumber.isPending ? t('common.loading') : t('common.save')}
      </Button>
    </div>
  )
}

/**
 * One free-text rewards field (affiliate banner media/text). The input mirrors
 * the server value, trims before saving and respects the server-side character
 * cap; an empty value is a valid way to clear the banner.
 */
function RewardTextForm({ itemKey, value }: { itemKey: AdminRewardsSettingKey; value: string }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [textInput, setTextInput] = useState(value)
  const [textError, setTextError] = useState('')

  useEffect(() => {
    setTextInput(value)
  }, [value])

  const max = itemKey === 'affiliate_banner_media' ? BANNER_MEDIA_MAX : BANNER_TEXT_MAX

  const saveText = useMutation({
    mutationFn: (next: string) => adminRewardsSettingsSet(itemKey, next),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setTextError('')
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setTextError(message)
      haptic.notification('error')
      toast.error(message)
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
  })

  const trimmed = textInput.trim()
  const tooLong = trimmed.length > max

  const submitText = () => {
    if (tooLong) return
    setTextError('')
    saveText.mutate(trimmed)
  }

  return (
    <div className="space-y-1">
      <Label htmlFor={`admin-rewards-${itemKey}`}>{t(REWARD_LABELS[itemKey])}</Label>
      <Input
        id={`admin-rewards-${itemKey}`}
        autoComplete="off"
        maxLength={max}
        value={textInput}
        onChange={(event) => {
          setTextInput(event.target.value)
          setTextError('')
        }}
      />
      {textError ? (
        <p role="alert" className="text-[11px] text-destructive">
          {textError}
        </p>
      ) : null}
      <Button
        size="sm"
        data-testid={`admin-rewards-save-${itemKey}`}
        disabled={saveText.isPending || tooLong}
        onClick={submitText}
      >
        {saveText.isPending ? t('common.loading') : t('common.save')}
      </Button>
    </div>
  )
}

/**
 * Rewards settings section: lottery, wheel and affiliate allow-listed fields.
 * Every control owns its mutation state, inline error and pending disable, and
 * all writes refresh the admin query cache so the shown state matches the
 * server. Single-field settings need no confirmation sheet.
 */
export function AdminRewardsSettings() {
  const { t } = useI18n()
  const rewards = useAdminRewardsSettings(true)
  const data = rewards.data

  return (
    <section className="space-y-3" data-testid="admin-rewards-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Gift className="size-4 text-brand" aria-hidden />
        {t('admin.rewardsSettingsTitle')}
        <HelpMark
          label={t('help.settings.rewards.title')}
          title={t('help.settings.rewards.title')}
        >
          {t('help.settings.rewards.body')}
        </HelpMark>
      </h2>

      {rewards.isPending ? (
        <ListSkeleton rows={3} />
      ) : rewards.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(rewards.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void rewards.refetch()}
        />
      ) : data ? (
        <div className="space-y-3">
          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.rewardsLotteryTitle')}</h3>
            <ul className="divide-y divide-border">
              {LOTTERY_TOGGLES.map((itemKey) => (
                <RewardToggle key={itemKey} itemKey={itemKey} checked={data[itemKey]} />
              ))}
            </ul>
            {LOTTERY_NUMBERS.map((itemKey) => (
              <RewardNumberForm key={itemKey} itemKey={itemKey} value={data[itemKey]} />
            ))}
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.rewardsWheelTitle')}</h3>
            <ul className="divide-y divide-border">
              {WHEEL_TOGGLES.map((itemKey) => (
                <RewardToggle key={itemKey} itemKey={itemKey} checked={data[itemKey]} />
              ))}
            </ul>
            {WHEEL_NUMBERS.map((itemKey) => (
              <RewardNumberForm key={itemKey} itemKey={itemKey} value={data[itemKey]} />
            ))}
          </div>

          <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
            <h3 className="text-xs font-semibold">{t('admin.rewardsAffiliateTitle')}</h3>
            <ul className="divide-y divide-border">
              {AFFILIATE_TOGGLES.map((itemKey) => (
                <RewardToggle key={itemKey} itemKey={itemKey} checked={data[itemKey]} />
              ))}
            </ul>
            {AFFILIATE_NUMBERS.map((itemKey) => (
              <RewardNumberForm key={itemKey} itemKey={itemKey} value={data[itemKey]} />
            ))}
            {AFFILIATE_TEXTS.map((itemKey) => (
              <RewardTextForm key={itemKey} itemKey={itemKey} value={data[itemKey]} />
            ))}
          </div>
        </div>
      ) : null}
    </section>
  )
}
