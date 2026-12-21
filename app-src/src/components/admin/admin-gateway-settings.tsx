import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CreditCard } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminAdvancedSettingsSet } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { parseIntegerInput } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { queryKeys, useAdminAdvancedSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminAdvancedGateway } from '../../lib/types'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'
import { Switch } from '../ui/switch'

interface GatewayDraft {
  enabled: boolean
  min: string
  max: string
  cashback: string
}

/**
 * Gateway settings card: one catalog row per server-provided gateway with an
 * enabled switch, bounded min/max amounts and an optional cashback. The
 * gateway identity and label always come from the server DTO, never input.
 */
export function AdminGatewaySettings() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const settings = useAdminAdvancedSettings(true)
  const gateways = settings.data?.gateways

  const [drafts, setDrafts] = useState<Record<string, GatewayDraft>>({})
  const [rowErrors, setRowErrors] = useState<Record<string, string>>({})

  // Seed from a value signature so a background refetch with unchanged server
  // values never overwrites edits in progress (same pattern as the other cards).
  const serverSignature = gateways
    ? gateways
        .map((item) => [item.gateway, item.enabled, item.min, item.max, item.cashback].join(':'))
        .join('|')
    : ''
  useEffect(() => {
    if (!gateways) return
    const next: Record<string, GatewayDraft> = {}
    for (const item of gateways) {
      next[item.gateway] = {
        enabled: item.enabled,
        min: String(item.min),
        max: String(item.max),
        cashback: item.cashback === null ? '' : String(item.cashback),
      }
    }
    setDrafts(next)
    // gateways is captured through serverSignature; the array identity changes
    // on every refetch and must not retrigger the seed.
  }, [serverSignature])

  const save = useMutation({
    mutationFn: (fields: Record<string, string | number | boolean>) =>
      adminAdvancedSettingsSet('gateway', fields),
    onSuccess: (_result, fields) => {
      haptic.notification('success')
      toast.success(t('admin.advancedSaved'))
      setRowErrors((current) => ({ ...current, [String(fields.gateway)]: '' }))
      void queryClient.invalidateQueries({ queryKey: queryKeys.adminAdvancedSettings })
    },
    onError: (error, fields) => {
      const message = apiErrorMessage(error, t)
      setRowErrors((current) => ({ ...current, [String(fields.gateway)]: message }))
      haptic.notification('error')
      toast.error(message)
    },
  })

  const patchDraft = (gateway: string, patch: Partial<GatewayDraft>) => {
    setDrafts((current) => {
      const existing = current[gateway]
      return existing ? { ...current, [gateway]: { ...existing, ...patch } } : current
    })
    setRowErrors((current) => ({ ...current, [gateway]: '' }))
  }

  const submit = (item: AdminAdvancedGateway) => {
    const draft = drafts[item.gateway]
    if (!draft) return
    const min = parseIntegerInput(draft.min)
    const max = parseIntegerInput(draft.max)
    if (min === null || max === null) {
      setRowErrors((current) => ({ ...current, [item.gateway]: t('admin.invalidNumber') }))
      return
    }
    // max = 0 means unlimited on the backend/payment side, so only compare
    // when a positive cap is set.
    if (max > 0 && min > max) {
      setRowErrors((current) => ({
        ...current,
        [item.gateway]: t('admin.gatewayMinMaxInvalid'),
      }))
      return
    }
    const mappedCashback = item.cashback !== null
    const cashback = mappedCashback ? parseIntegerInput(draft.cashback) : null
    if (mappedCashback && cashback === null) {
      setRowErrors((current) => ({ ...current, [item.gateway]: t('admin.invalidNumber') }))
      return
    }
    setRowErrors((current) => ({ ...current, [item.gateway]: '' }))
    save.mutate({
      gateway: item.gateway,
      enabled: draft.enabled,
      min,
      max,
      ...(cashback !== null ? { cashback } : {}),
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-gateway-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <CreditCard className="size-4 text-brand" aria-hidden />
        {t('admin.gatewaysTitle')}
        <HelpMark
          label={t('help.settings.gateways.title')}
          title={t('help.settings.gateways.title')}
        >
          {t('help.settings.gateways.body')}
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
      ) : gateways ? (
        <ul className="divide-y divide-border rounded-2xl border border-border bg-card p-3 shadow-sm">
          {gateways.map((item) => {
            const draft = drafts[item.gateway]
            if (!draft) return null
            const pending = save.isPending && save.variables?.gateway === item.gateway
            const idPrefix = `admin-gateway-${item.gateway}`
            return (
              <li key={item.gateway} className="space-y-2 py-3 first:pt-0 last:pb-0">
                <div className="flex items-center justify-between gap-3">
                  <bdi dir="ltr" className="min-w-0 flex-1 text-xs font-medium">
                    {item.label}
                  </bdi>
                  <Switch
                    checked={draft.enabled}
                    onCheckedChange={(next) => {
                      haptic.selection()
                      patchDraft(item.gateway, { enabled: next })
                    }}
                    label={t('admin.gatewayEnabled')}
                  />
                </div>

                <div className="grid gap-2 sm:grid-cols-3">
                  <div className="space-y-1">
                    <Label htmlFor={`${idPrefix}-min`}>{t('admin.gatewayMin')}</Label>
                    <Input
                      id={`${idPrefix}-min`}
                      dir="ltr"
                      inputMode="numeric"
                      value={draft.min}
                      onChange={(event) => patchDraft(item.gateway, { min: event.target.value })}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label htmlFor={`${idPrefix}-max`}>{t('admin.gatewayMax')}</Label>
                    <Input
                      id={`${idPrefix}-max`}
                      dir="ltr"
                      inputMode="numeric"
                      value={draft.max}
                      onChange={(event) => patchDraft(item.gateway, { max: event.target.value })}
                    />
                  </div>
                  <div className="space-y-1">
                    <Label htmlFor={`${idPrefix}-cashback`}>{t('admin.gatewayCashback')}</Label>
                    <Input
                      id={`${idPrefix}-cashback`}
                      dir="ltr"
                      inputMode="numeric"
                      disabled={item.cashback === null}
                      value={draft.cashback}
                      onChange={(event) =>
                        patchDraft(item.gateway, { cashback: event.target.value })
                      }
                    />
                  </div>
                </div>

                {rowErrors[item.gateway] ? (
                  <p role="alert" className="text-[11px] text-destructive">
                    {rowErrors[item.gateway]}
                  </p>
                ) : null}

                <Button
                  size="sm"
                  data-testid={`admin-gateway-save-${item.gateway}`}
                  disabled={pending}
                  onClick={() => submit(item)}
                >
                  {pending ? t('common.loading') : t('admin.advancedSave')}
                </Button>
              </li>
            )
          })}
        </ul>
      ) : null}
    </section>
  )
}
