import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Settings } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { toast } from 'sonner'

import { adminSettingsSet } from '../../lib/admin-actions'
import { cn } from '../../lib/cn'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { useAdminSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminSettingsGroup } from '../../lib/types'
import { HelpMark } from '../ui/help-mark'
import { ErrorState, ListSkeleton } from '../ui/state'

interface SettingItem {
  key: string
  labelKey: TranslationKey
}

interface SettingSection {
  group: AdminSettingsGroup
  dataKey: 'miniapp_features' | 'feature_switches' | 'cron_features'
  titleKey: TranslationKey
  items: readonly SettingItem[]
}

const MINIAPP_FEATURES: readonly SettingItem[] = [
  { key: 'toggle_service', labelKey: 'admin.miniappFeature.toggle_service' },
  { key: 'edit_note', labelKey: 'admin.miniappFeature.edit_note' },
  { key: 'report_issue', labelKey: 'admin.miniappFeature.report_issue' },
  { key: 'delete_expired', labelKey: 'admin.miniappFeature.delete_expired' },
  { key: 'change_link', labelKey: 'admin.miniappFeature.change_link' },
  { key: 'ticket_status', labelKey: 'admin.miniappFeature.ticket_status' },
  { key: 'channel_check', labelKey: 'admin.miniappFeature.channel_check' },
  { key: 'usertest', labelKey: 'admin.miniappFeature.usertest' },
  { key: 'delete_service', labelKey: 'admin.miniappFeature.delete_service' },
  { key: 'auto_renew', labelKey: 'admin.miniappFeature.auto_renew' },
]

const FEATURE_SWITCHES: readonly SettingItem[] = [
  { key: 'statusbot', labelKey: 'admin.featureSwitch.statusbot' },
  { key: 'role', labelKey: 'admin.featureSwitch.role' },
  { key: 'notifnew', labelKey: 'admin.featureSwitch.notifnew' },
  { key: 'usernamebtn', labelKey: 'admin.featureSwitch.usernamebtn' },
  { key: 'inlinebtnmain', labelKey: 'admin.featureSwitch.inlinebtnmain' },
  { key: 'modern_buttons', labelKey: 'admin.featureSwitch.modern_buttons' },
  { key: 'rich_messages', labelKey: 'admin.featureSwitch.rich_messages' },
  { key: 'keyconfig', labelKey: 'admin.featureSwitch.keyconfig' },
  { key: 'statussupportpv', labelKey: 'admin.featureSwitch.statussupportpv' },
  { key: 'btn_status_category', labelKey: 'admin.featureSwitch.btn_status_category' },
  { key: 'linkappstatus', labelKey: 'admin.featureSwitch.linkappstatus' },
  { key: 'Authenticationphone', labelKey: 'admin.featureSwitch.Authenticationphone' },
  { key: 'Authenticationiran', labelKey: 'admin.featureSwitch.Authenticationiran' },
  { key: 'verifystart', labelKey: 'admin.featureSwitch.verifystart' },
  { key: 'verifybyuser', labelKey: 'admin.featureSwitch.verifybyuser' },
  { key: 'bulkbuy', labelKey: 'admin.featureSwitch.bulkbuy' },
  { key: 'compycart', labelKey: 'admin.featureSwitch.compycart' },
  { key: 'cardprotect', labelKey: 'admin.featureSwitch.cardprotect' },
  { key: 'Debtsettlement', labelKey: 'admin.featureSwitch.Debtsettlement' },
  { key: 'alert_balance', labelKey: 'admin.featureSwitch.alert_balance' },
  { key: 'changeloc', labelKey: 'admin.featureSwitch.changeloc' },
  { key: 'statusnamecustom', labelKey: 'admin.featureSwitch.statusnamecustom' },
  { key: 'statusnamecustomf', labelKey: 'admin.featureSwitch.statusnamecustomf' },
  { key: 'customtime_zero_approval', labelKey: 'admin.featureSwitch.customtime_zero_approval' },
  { key: 'ocr_enabled', labelKey: 'admin.featureSwitch.ocr_enabled' },
]

const CRON_FEATURES: readonly SettingItem[] = [
  { key: 'test', labelKey: 'admin.cronFeature.test' },
  { key: 'day', labelKey: 'admin.cronFeature.day' },
  { key: 'volume', labelKey: 'admin.cronFeature.volume' },
  { key: 'remove', labelKey: 'admin.cronFeature.remove' },
  { key: 'remove_volume', labelKey: 'admin.cronFeature.remove_volume' },
  { key: 'on_hold', labelKey: 'admin.cronFeature.on_hold' },
  { key: 'autoextend', labelKey: 'admin.cronFeature.autoextend' },
  { key: 'uptime_node', labelKey: 'admin.cronFeature.uptime_node' },
  { key: 'uptime_panel', labelKey: 'admin.cronFeature.uptime_panel' },
]

const SECTIONS: readonly SettingSection[] = [
  {
    group: 'miniapp_features',
    dataKey: 'miniapp_features',
    titleKey: 'admin.miniappFeaturesTitle',
    items: MINIAPP_FEATURES,
  },
  {
    group: 'feature_switch',
    dataKey: 'feature_switches',
    titleKey: 'admin.featureSwitchesTitle',
    items: FEATURE_SWITCHES,
  },
  {
    group: 'cron_feature',
    dataKey: 'cron_features',
    titleKey: 'admin.cronFeaturesTitle',
    items: CRON_FEATURES,
  },
]

/**
 * One setting switch row owning its own mutation observer, pending flag and
 * inline error state. Independent row state means concurrent toggles never
 * overwrite each other's pending key, and a failed write keeps its message
 * beside the affected row while invalidating the admin query to revert.
 */
function SettingToggle({
  group,
  item,
  checked,
}: {
  group: AdminSettingsGroup
  item: SettingItem
  checked: boolean
}) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [toggleError, setToggleError] = useState('')

  const saveSetting = useMutation({
    mutationFn: (enabled: boolean) => adminSettingsSet(group, item.key, enabled),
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
          data-testid={`admin-setting-${group}-${item.key}`}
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
 * Settings tab: three explicit allow-listed boolean maps (mini app
 * features, bot feature switches, cron features). Each row writes only its
 * own group/key through `admin_settings_set` and refreshes the admin query
 * cache on both success and failure so the shown state always matches the
 * server.
 */
export function AdminSettings() {
  const { t } = useI18n()
  const settings = useAdminSettings(true)

  const sectionHelp: Partial<Record<AdminSettingsGroup, ReactNode>> = {
    miniapp_features: (
      <HelpMark
        label={t('help.settings.features.title')}
        title={t('help.settings.features.title')}
      >
        {t('help.settings.features.body')}
      </HelpMark>
    ),
    feature_switch: (
      <HelpMark
        label={t('help.settings.switches.title')}
        title={t('help.settings.switches.title')}
      >
        {t('help.settings.switches.body')}
      </HelpMark>
    ),
  }

  return (
    <section className="space-y-3" data-testid="admin-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Settings className="size-4 text-brand" aria-hidden />
        {t('admin.settingsTitle')}
      </h2>

      {settings.isPending ? (
        <ListSkeleton rows={3} />
      ) : settings.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(settings.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void settings.refetch()}
        />
      ) : (
        <div className="space-y-4">
          {SECTIONS.map((section) => {
            const values = (settings.data?.[section.dataKey] ?? {}) as Record<string, boolean>
            return (
              <div
                key={section.group}
                className="rounded-2xl border border-border bg-card p-3 shadow-sm"
              >
                <h3 className="mb-1 flex items-center gap-1.5 text-xs font-semibold">
                  {t(section.titleKey)}
                  {sectionHelp[section.group]}
                </h3>
                <ul className="divide-y divide-border">
                  {section.items.map((item) => (
                    <SettingToggle
                      key={item.key}
                      group={section.group}
                      item={item}
                      checked={values[item.key] === true}
                    />
                  ))}
                </ul>
              </div>
            )
          })}
        </div>
      )}
    </section>
  )
}
