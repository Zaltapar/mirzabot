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
      className={cn(
        'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors disabled:opacity-50',
        checked ? 'bg-primary' : 'bg-muted',
      )}
    >
      <span
        className={cn(
          'absolute top-0.5 size-5 rounded-full bg-white shadow transition-all',
          pending && 'animate-pulse',
          checked ? 'start-[calc(100%-1.375rem)]' : 'start-0.5',
        )}
      />
    </button>
  )
}
