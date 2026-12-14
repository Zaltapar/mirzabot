import { cn } from '../../lib/cn'

interface SwitchProps {
  checked: boolean
  onCheckedChange: (checked: boolean) => void
  disabled?: boolean
  pending?: boolean
  label: string
}

/** Logical-direction switch (thumb uses start/end, so RTL mirrors correctly). */
export function Switch({ checked, onCheckedChange, disabled, pending, label }: SwitchProps) {
  return (
    <button
      type="button"
      role="switch"
      aria-checked={checked}
      aria-label={label}
      aria-busy={pending || undefined}
      disabled={disabled || pending}
      onClick={() => onCheckedChange(!checked)}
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
            checked ? 'bg-primary-foreground start-[calc(100%-1.75rem)]' : 'bg-white start-1',
          )}
        />
      </span>
    </button>
  )
}
