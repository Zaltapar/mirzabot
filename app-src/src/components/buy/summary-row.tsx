import type { ReactNode } from 'react'

import { cn } from '../../lib/cn'

export function SummaryRow({
  label,
  children,
  strong = false,
}: {
  label: string
  children: ReactNode
  strong?: boolean
}) {
  return (
    <div className="flex items-center justify-between gap-3 py-1.5 text-sm">
      <span className="shrink-0 text-muted-foreground">{label}</span>
      <span
        className={cn(
          'min-w-0 truncate text-end font-medium',
          strong && 'text-base font-bold',
        )}
      >
        {children}
      </span>
    </div>
  )
}
