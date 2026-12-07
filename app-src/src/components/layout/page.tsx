import type { ReactNode } from 'react'

import { cn } from '../../lib/cn'

interface PageProps {
  title: string
  subtitle?: string
  action?: ReactNode
  children: ReactNode
  className?: string
}

/** Shared screen frame: RTL-safe heading block + content column. */
export function Page({ title, subtitle, action, children, className }: PageProps) {
  return (
    <div className={cn('px-safe-page mx-auto w-full max-w-md pb-6', className)}>
      <header className="pt-safe-page flex items-start justify-between gap-3 pb-4">
        <div className="min-w-0">
          <h1 className="truncate text-xl font-bold tracking-tight">{title}</h1>
          {subtitle ? (
            <p className="mt-1 text-sm leading-6 text-muted-foreground">{subtitle}</p>
          ) : null}
        </div>
        {action ? <div className="shrink-0">{action}</div> : null}
      </header>
      {children}
    </div>
  )
}
