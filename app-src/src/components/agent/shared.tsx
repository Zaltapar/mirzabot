import { RefreshCw, type LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'

import { useI18n } from '../../lib/i18n'
import { Card, CardContent, CardHeader, CardTitle } from '../ui/card'

interface AgentSectionProps {
  title: ReactNode
  icon: LucideIcon
  action?: ReactNode
  children: ReactNode
  className?: string
}

/** Card section with an icon title, used by every agent tab. */
export function AgentSection({ title, icon: Icon, action, children, className }: AgentSectionProps) {
  return (
    <Card className={className}>
      <CardHeader className="flex flex-row items-center justify-between gap-2 pb-2">
        <CardTitle className="flex min-w-0 items-center gap-2 text-sm">
          <Icon className="size-4 shrink-0 text-primary" aria-hidden />
          <span className="truncate">{title}</span>
        </CardTitle>
        {action ? <div className="shrink-0">{action}</div> : null}
      </CardHeader>
      <CardContent>{children}</CardContent>
    </Card>
  )
}

/** Label/value row used inside agent cards. */
export function AgentInfoRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-border py-2 text-sm last:border-b-0">
      <span className="shrink-0 text-muted-foreground">{label}</span>
      <span className="min-w-0 truncate text-end font-medium">{children}</span>
    </div>
  )
}

/** Compact stat block for the overview grid. */
export function AgentStatTile({
  label,
  value,
  hint,
}: {
  label: string
  value: ReactNode
  hint?: ReactNode
}) {
  return (
    <div className="rounded-xl bg-muted/60 px-2 py-2 text-center">
      <p className="truncate text-[10px] text-muted-foreground">{label}</p>
      <p className="mt-0.5 truncate text-sm font-bold tabular-nums">{value}</p>
      {hint ? <p className="truncate text-[10px] text-muted-foreground">{hint}</p> : null}
    </div>
  )
}

/** Pull-to-refresh status strip shared by the agent lists. */
export function AgentPullIndicator({
  pull,
  refreshing,
  threshold,
}: {
  pull: number
  refreshing: boolean
  threshold: number
}) {
  const { t } = useI18n()
  return (
    <div
      className="flex items-center justify-center overflow-hidden text-[11px] text-muted-foreground transition-[height]"
      style={{ height: refreshing ? 36 : pull }}
      aria-live="polite"
    >
      {refreshing ? (
        <span className="flex items-center gap-2">
          <RefreshCw className="size-3.5 animate-spin" aria-hidden />
          {t('services.refreshing')}
        </span>
      ) : pull > 0 ? (
        <span>{t(pull >= threshold ? 'services.release' : 'services.pull')}</span>
      ) : null}
    </div>
  )
}
