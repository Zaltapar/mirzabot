import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Timer } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminAdvancedSettingsSet } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { parseIntegerInput } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { queryKeys, useAdminAdvancedSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'
import { Switch } from '../ui/switch'

type RuntimeBooleanKey =
  | 'payg_enabled'
  | 'cleanup_enabled'
  | 'cleanup_notify'
  | 'card_protect_content'
  | 'import_sub_enabled'

const RUNTIME_SWITCHES: ReadonlyArray<{
  key: RuntimeBooleanKey
  labelKey: TranslationKey
  hintKey?: TranslationKey
}> = [
  { key: 'payg_enabled', labelKey: 'admin.paygEnabled' },
  { key: 'cleanup_enabled', labelKey: 'admin.cleanupEnabled' },
  { key: 'cleanup_notify', labelKey: 'admin.cleanupNotify' },
  { key: 'card_protect_content', labelKey: 'admin.cardProtectContent' },
  { key: 'import_sub_enabled', labelKey: 'admin.importSubEnabled', hintKey: 'admin.importSubEnabledHint' },
]

const CLEANUP_DAYS_MIN = 1
const CLEANUP_DAYS_MAX = 3650
const OWNER_INACTIVE_DAYS_MIN = 0
const OWNER_INACTIVE_DAYS_MAX = 3650

interface RuntimeDraft {
  payg_enabled: boolean
  cleanup_enabled: boolean
  cleanup_notify: boolean
  card_protect_content: boolean
  import_sub_enabled: boolean
  cleanup_days: string
  owner_inactive_days: string
}

function boundedDays(value: string, min: number, max: number): number | null {
  const parsed = parseIntegerInput(value)
  return parsed === null || parsed < min || parsed > max ? null : parsed
}

/**
 * Runtime and cleanup settings card: five switches plus bounded day counts.
 * The save sends only fields changed since the last server value, and the
 * server query is invalidated afterwards so the form reseeds from the truth.
 */
export function AdminRuntimeSettings() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const settings = useAdminAdvancedSettings(true)
  const runtime = settings.data?.runtime

  const [draft, setDraft] = useState<RuntimeDraft | null>(null)
  const [saveError, setSaveError] = useState('')

  // Seed from primitives so a background refetch with unchanged server values
  // never overwrites edits in progress (same pattern as the card settings).
  const serverPayg = runtime?.payg_enabled
  const serverCleanupEnabled = runtime?.cleanup_enabled
  const serverCleanupNotify = runtime?.cleanup_notify
  const serverCardProtect = runtime?.card_protect_content
  const serverImportSub = runtime?.import_sub_enabled
  const serverImportMenuButton = runtime?.import_menu_button
  const serverCleanupDays = runtime?.cleanup_days
  const serverOwnerInactiveDays = runtime?.owner_inactive_days
  useEffect(() => {
    if (
      serverPayg === undefined ||
      serverCleanupEnabled === undefined ||
      serverCleanupNotify === undefined ||
      serverCardProtect === undefined ||
      serverImportSub === undefined ||
      serverImportMenuButton === undefined ||
      serverCleanupDays === undefined ||
      serverOwnerInactiveDays === undefined
    ) {
      return
    }
    setDraft({
      payg_enabled: serverPayg,
      cleanup_enabled: serverCleanupEnabled,
      cleanup_notify: serverCleanupNotify,
      card_protect_content: serverCardProtect,
      // Effective availability: a raw "on" flag with no main-menu button is
      // rendered off so one save can repair both (the server re-adds it).
      import_sub_enabled: serverImportSub === true && serverImportMenuButton === true,
      cleanup_days: String(serverCleanupDays),
      owner_inactive_days: String(serverOwnerInactiveDays),
    })
  }, [
    serverPayg,
    serverCleanupEnabled,
    serverCleanupNotify,
    serverCardProtect,
    serverImportSub,
    serverImportMenuButton,
    serverCleanupDays,
    serverOwnerInactiveDays,
  ])

  const save = useMutation({
    mutationFn: (fields: Record<string, string | number | boolean>) =>
      adminAdvancedSettingsSet('runtime', fields),
    onSuccess: (result) => {
      haptic.notification('success')
      toast.success(result.keyboard_updated ? t('admin.importMenuRestored') : t('admin.advancedSaved'))
      setSaveError('')
      void queryClient.invalidateQueries({ queryKey: queryKeys.adminAdvancedSettings })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setSaveError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const patchDraft = (patch: Partial<RuntimeDraft>) => {
    setDraft((current) => (current ? { ...current, ...patch } : current))
    setSaveError('')
  }

  const submit = () => {
    if (!runtime || !draft) return
    const cleanupDays = boundedDays(draft.cleanup_days, CLEANUP_DAYS_MIN, CLEANUP_DAYS_MAX)
    const ownerInactiveDays = boundedDays(
      draft.owner_inactive_days,
      OWNER_INACTIVE_DAYS_MIN,
      OWNER_INACTIVE_DAYS_MAX,
    )
    if (cleanupDays === null || ownerInactiveDays === null) {
      setSaveError(t('admin.invalidNumber'))
      return
    }
    const fields: Record<string, string | number | boolean> = {}
    for (const { key } of RUNTIME_SWITCHES) {
      // The import switch diffs against effective availability, not the raw
      // column: when the flag is on but the menu button is missing the draft
      // starts off, and turning it on posts true so the server restores it.
      const serverValue =
        key === 'import_sub_enabled'
          ? runtime.import_sub_enabled && runtime.import_menu_button
          : runtime[key]
      if (draft[key] !== serverValue) fields[key] = draft[key]
    }
    if (cleanupDays !== runtime.cleanup_days) fields.cleanup_days = cleanupDays
    if (ownerInactiveDays !== runtime.owner_inactive_days) {
      fields.owner_inactive_days = ownerInactiveDays
    }
    if (Object.keys(fields).length === 0) return
    setSaveError('')
    save.mutate(fields)
  }

  return (
    <section className="space-y-3" data-testid="admin-runtime-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Timer className="size-4 text-brand" aria-hidden />
        {t('admin.runtimeTitle')}
        <HelpMark
          label={t('help.settings.runtime.title')}
          title={t('help.settings.runtime.title')}
        >
          {t('help.settings.runtime.body')}
        </HelpMark>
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
      ) : runtime && draft ? (
        <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
          <ul className="divide-y divide-border">
            {RUNTIME_SWITCHES.map((item) => (
              <li key={item.key} className="flex items-center justify-between gap-3 py-2">
                <span className="min-w-0 flex-1">
                  <span className="block text-xs">{t(item.labelKey)}</span>
                  {item.hintKey ? (
                    <span className="mt-0.5 block text-[10px] leading-4 text-muted-foreground">
                      {t(item.hintKey)}
                    </span>
                  ) : null}
                </span>
                <Switch
                  checked={draft[item.key]}
                  onCheckedChange={(next) => {
                    haptic.selection()
                    patchDraft({ [item.key]: next })
                  }}
                  label={t(item.labelKey)}
                />
              </li>
            ))}
          </ul>

          <div className="grid gap-2 border-t border-border pt-2 sm:grid-cols-2">
            <div className="space-y-1">
              <Label htmlFor="admin-runtime-cleanup-days">{t('admin.cleanupDays')}</Label>
              <Input
                id="admin-runtime-cleanup-days"
                dir="ltr"
                inputMode="numeric"
                min={CLEANUP_DAYS_MIN}
                max={CLEANUP_DAYS_MAX}
                value={draft.cleanup_days}
                onChange={(event) => patchDraft({ cleanup_days: event.target.value })}
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-runtime-owner-inactive-days">
                {t('admin.ownerInactiveDays')}
              </Label>
              <Input
                id="admin-runtime-owner-inactive-days"
                dir="ltr"
                inputMode="numeric"
                min={OWNER_INACTIVE_DAYS_MIN}
                max={OWNER_INACTIVE_DAYS_MAX}
                value={draft.owner_inactive_days}
                onChange={(event) => patchDraft({ owner_inactive_days: event.target.value })}
              />
            </div>
          </div>

          {saveError ? (
            <p role="alert" className="text-[11px] text-destructive">
              {saveError}
            </p>
          ) : null}

          <Button
            size="sm"
            data-testid="admin-runtime-save"
            disabled={save.isPending}
            onClick={submit}
          >
            {save.isPending ? t('common.loading') : t('admin.advancedSave')}
          </Button>
        </div>
      ) : null}
    </section>
  )
}
