import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Store } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminShopSettingsSet } from '../../lib/admin-actions'
import { cn } from '../../lib/cn'
import { apiErrorMessage } from '../../lib/error-message'
import { parseIntegerInput } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { useAdminShopSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminShopSettingKey } from '../../lib/types'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

interface ShopSwitch {
  key: AdminShopSettingKey
  labelKey: TranslationKey
}

/** Explicit allow-list of boolean shop switches, in display order. */
const SHOP_SWITCHES: readonly ShopSwitch[] = [
  { key: 'globalsale', labelKey: 'admin.shopSetting.globalsale' },
  { key: 'discount_code_entry', labelKey: 'admin.shopSetting.discount_code_entry' },
  { key: 'extra_volume', labelKey: 'admin.shopSetting.extra_volume' },
  { key: 'direct_buy', labelKey: 'admin.shopSetting.direct_buy' },
  { key: 'time_extra', labelKey: 'admin.shopSetting.time_extra' },
  { key: 'disorder_report', labelKey: 'admin.shopSetting.disorder_report' },
  { key: 'general_category', labelKey: 'admin.shopSetting.general_category' },
  { key: 'category_time', labelKey: 'admin.shopSetting.category_time' },
  { key: 'change_service_status', labelKey: 'admin.shopSetting.change_service_status' },
  { key: 'show_price', labelKey: 'admin.shopSetting.show_price' },
  { key: 'show_config', labelKey: 'admin.shopSetting.show_config' },
  { key: 'refund_button', labelKey: 'admin.shopSetting.refund_button' },
]

/**
 * One shop switch row owning its own mutation observer, pending flag and
 * inline error state, so concurrent toggles never overwrite each other and a
 * failed write keeps its message beside the affected row.
 */
function ShopSettingToggle({ item, checked }: { item: ShopSwitch; checked: boolean }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [toggleError, setToggleError] = useState('')

  const saveSetting = useMutation({
    mutationFn: (enabled: boolean) => adminShopSettingsSet(item.key, enabled),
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

  return (
    <li className="flex flex-col gap-1 py-2">
      <div className="flex items-center justify-between gap-3">
        <span className="min-w-0 flex-1 text-xs">{t(item.labelKey)}</span>
        <button
          type="button"
          role="switch"
          aria-checked={checked}
          aria-label={t(item.labelKey)}
          aria-busy={pending || undefined}
          data-testid={`admin-shop-setting-${item.key}`}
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
 * Global sale percent form. The input mirrors the server value and is
 * validated as an integer 0..100 before the mutation is sent.
 */
function SalePercentForm({ percent }: { percent: number }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [percentInput, setPercentInput] = useState(String(percent))
  const [percentError, setPercentError] = useState('')

  useEffect(() => {
    setPercentInput(String(percent))
  }, [percent])

  const savePercent = useMutation({
    mutationFn: (value: number) => adminShopSettingsSet('globalsale_percent', value),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setPercentError('')
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setPercentError(message)
      haptic.notification('error')
      toast.error(message)
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
  })

  const submitPercent = () => {
    const parsed = parseIntegerInput(percentInput)
    if (parsed === null || parsed < 0 || parsed > 100) {
      setPercentError(t('admin.invalidNumber'))
      return
    }
    setPercentError('')
    savePercent.mutate(parsed)
  }

  return (
    <div className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm">
      <Label htmlFor="admin-shop-sale-percent">
        {t('admin.shopSetting.globalsale_percent')}
      </Label>
      <Input
        id="admin-shop-sale-percent"
        inputMode="numeric"
        autoComplete="off"
        value={percentInput}
        onChange={(event) => {
          setPercentInput(event.target.value)
          setPercentError('')
        }}
      />
      {percentError ? (
        <p role="alert" className="text-[11px] text-destructive">
          {percentError}
        </p>
      ) : null}
      <Button
        size="sm"
        data-testid="admin-shop-sale-percent-save"
        disabled={savePercent.isPending}
        onClick={submitPercent}
      >
        {savePercent.isPending ? t('common.loading') : t('admin.shopSalePercentSave')}
      </Button>
    </div>
  )
}

/**
 * Shop settings section: twelve explicit boolean switches plus the global sale
 * percent. Every write is allow-listed server-side and refreshes the admin
 * query cache on success and failure so the shown state matches the server.
 */
export function AdminShopSettings() {
  const { t } = useI18n()
  const shop = useAdminShopSettings(true)
  const data = shop.data

  return (
    <section className="space-y-3" data-testid="admin-shop-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Store className="size-4 text-brand" aria-hidden />
        {t('admin.shopSettingsTitle')}
        <HelpMark label={t('help.settings.shop.title')} title={t('help.settings.shop.title')}>
          {t('help.settings.shop.body')}
        </HelpMark>
      </h2>

      {shop.isPending ? (
        <ListSkeleton rows={3} />
      ) : shop.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(shop.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void shop.refetch()}
        />
      ) : data ? (
        <div className="space-y-3">
          <div className="rounded-2xl border border-border bg-card p-3 shadow-sm">
            <ul className="divide-y divide-border">
              {SHOP_SWITCHES.map((item) => (
                <ShopSettingToggle
                  key={item.key}
                  item={item}
                  checked={data[item.key] === true}
                />
              ))}
            </ul>
          </div>
          <SalePercentForm percent={data.globalsale_percent} />
        </div>
      ) : null}
    </section>
  )
}
