import { ChevronRight, RefreshCw, Wallet } from 'lucide-react'
import type { ReactElement } from 'react'

import { formatNumber } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { haptic } from '../../lib/telegram'
import type { AutoRenewState } from '../../lib/types'
import { Amount } from '../ui/amount'
import { Button } from '../ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '../ui/card'
import { Switch } from '../ui/switch'

interface AutoRenewCardProps {
  state: AutoRenewState
  balance: number
  offPending: boolean
  onEnable: () => void
  onEdit: () => void
  onDisable: () => void
}

/**
 * Auto-renew summary card on the service detail (§B.5).
 *
 * Render matrix (flag / eligible / enabled):
 * - enabled: always rendered, even with the flag off or an ineligible
 *   service, because stopping renewals must stay possible; in that case the
 *   card exposes only Off (BC8).
 * - not enabled: rendered only when flag && eligible (the screen gate), and
 *   the switch opens the setup sheet instead of writing.
 *
 * The summary row, which opens the same sheet prefilled, exists only when the
 * flag is on and the service is eligible (BC16).
 */
export function AutoRenewCard({
  state,
  balance,
  offPending,
  onEnable,
  onEdit,
  onDisable,
}: AutoRenewCardProps): ReactElement | null {
  const { t, lang } = useI18n()

  if (!state.enabled && !(state.flag && state.eligible)) return null

  const canSetup = state.flag && state.eligible
  const specLabel =
    state.mode === 'product' && state.product_name
      ? state.product_name
      : state.mode === 'volume_days' && state.volume_gb !== null && state.days !== null
        ? `${formatNumber(state.volume_gb, lang)} ${t('plans.gb')} / ${formatNumber(state.days, lang)} ${t('plans.daysUnit')}`
        : t('service.autoRenewCurrentSpec')

  return (
    <Card>
      <CardHeader className="flex-row items-center justify-between gap-2">
        <CardTitle className="flex items-center gap-2 text-sm">
          <RefreshCw className="size-4 text-brand" aria-hidden />
          {t('service.autoRenewTitle')}
        </CardTitle>
        {canSetup ? (
          <Switch
            checked={state.enabled}
            onCheckedChange={(next) => {
              haptic.selection()
              if (next) onEnable()
              else onDisable()
            }}
            pending={offPending}
            label={t('service.autoRenewTitle')}
          />
        ) : (
          <Button variant="outline" size="sm" onClick={onDisable} disabled={offPending}>
            {t('service.autoRenewOff')}
          </Button>
        )}
      </CardHeader>
      <CardContent className="space-y-2">
        {canSetup ? (
          <button
            type="button"
            onClick={onEdit}
            className="flex w-full items-center justify-between gap-2 rounded-xl border border-border bg-background p-3 text-sm transition-colors hover:bg-muted"
          >
            <span className="min-w-0 flex-1">
              <span className="block truncate font-medium">{specLabel}</span>
              <span className="mt-0.5 block text-[11px] text-muted-foreground">
                {t('service.autoRenewRetries')}: {formatNumber(state.retries, lang)}
              </span>
            </span>
            <ChevronRight className="size-4 shrink-0 text-muted-foreground rtl:rotate-180" aria-hidden />
          </button>
        ) : null}
        <p className="flex items-center justify-between gap-2 text-[11px] text-muted-foreground">
          <span className="flex items-center gap-1.5">
            <Wallet className="size-3.5" aria-hidden />
            {t('service.autoRenewWallet')}
          </span>
          <Amount value={balance} />
        </p>
      </CardContent>
    </Card>
  )
}
