import { ChevronRight, Store } from 'lucide-react'
import { Link } from 'react-router'

import { cn } from '../../lib/cn'
import { useI18n } from '../../lib/i18n'
import { haptic } from '../../lib/telegram'

/** Home/account entry to the representative console; render only when is_agent. */
export function AgentEntry({ className }: { className?: string }) {
  const { t } = useI18n()
  return (
    <Link
      to="/agent"
      onClick={() => haptic.selection()}
      className={cn(
        'flex items-center gap-3 rounded-2xl border border-border bg-card p-4 shadow-sm transition-colors hover:bg-muted',
        className,
      )}
    >
      <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary">
        <Store className="size-4" aria-hidden />
      </span>
      <span className="min-w-0 flex-1">
        <span className="block text-sm font-medium">{t('agent.entry')}</span>
        <span className="block truncate text-[11px] text-muted-foreground">
          {t('agent.entryHint')}
        </span>
      </span>
      <ChevronRight
        className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
        aria-hidden
      />
    </Link>
  )
}
