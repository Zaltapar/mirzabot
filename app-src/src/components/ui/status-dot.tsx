import { cn } from '../../lib/cn'

function tone(status: string): string {
  switch (status.trim().toLowerCase()) {
    case 'active':
      return 'bg-emerald-500'
    case 'disabled':
      return 'bg-muted-foreground'
    case 'expired':
    case 'end_of_time':
    case 'end_of_volume':
      return 'bg-destructive'
    case 'limited':
    case 'on_hold':
    case 'send_on_hold':
    case 'sendedwarn':
      return 'bg-amber-500'
    default:
      return 'bg-muted-foreground'
  }
}

/** Colored status dot with a soft halo, used on service cards. */
export function StatusDot({ status, className }: { status: string; className?: string }) {
  return (
    <span className={cn('relative flex size-2.5 shrink-0', className)} aria-hidden>
      <span className={cn('absolute inline-flex size-full rounded-full opacity-30', tone(status))} />
      <span className={cn('relative inline-flex size-2.5 rounded-full', tone(status))} />
    </span>
  )
}
