import { Home, Layers, UserRound } from 'lucide-react'
import { NavLink } from 'react-router'

import { cn } from '../../lib/cn'
import { useI18n, type TranslationKey } from '../../lib/i18n'

const items: Array<{ to: string; label: TranslationKey; icon: typeof Home; end: boolean }> = [
  { to: '/', label: 'nav.home', icon: Home, end: true },
  { to: '/plans', label: 'nav.plans', icon: Layers, end: false },
  { to: '/account', label: 'nav.account', icon: UserRound, end: false },
]

export function BottomNav() {
  const { t } = useI18n()

  return (
    <nav
      aria-label={t('app.name')}
      className="pb-safe fixed inset-x-0 bottom-0 z-40 border-t border-border bg-card/95 backdrop-blur"
    >
      <div className="mx-auto flex w-full max-w-md items-stretch px-2">
        {items.map(({ to, label, icon: Icon, end }) => (
          <NavLink
            key={to}
            to={to}
            end={end}
            className={({ isActive }) =>
              cn(
                'flex min-h-11 min-w-0 flex-1 flex-col items-center gap-1 rounded-xl px-2 py-2 text-[11px] font-medium transition-colors',
                isActive ? 'text-brand' : 'text-muted-foreground hover:text-foreground',
              )
            }
          >
            {({ isActive }) => (
              <>
                <Icon className={cn('size-5', isActive && 'stroke-[2.4]')} aria-hidden />
                <span className="truncate">{t(label)}</span>
              </>
            )}
          </NavLink>
        ))}
      </div>
    </nav>
  )
}
