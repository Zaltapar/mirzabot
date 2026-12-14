import { cn } from '../../lib/cn'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { haptic } from '../../lib/telegram'

export interface StatusChipOption<T extends string> {
  id: T
  labelKey: TranslationKey
}

interface StatusChipsProps<T extends string> {
  options: ReadonlyArray<StatusChipOption<T>>
  value: T
  onChange: (value: T) => void
  label: string
}

/** Scrollable status filter row shared by both history tabs. */
export function StatusChips<T extends string>({
  options,
  value,
  onChange,
  label,
}: StatusChipsProps<T>) {
  const { t } = useI18n()
  return (
    <div
      className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1"
      role="group"
      aria-label={label}
    >
      {options.map((option) => (
        <button
          key={option.id || 'all'}
          type="button"
          aria-pressed={value === option.id}
          onClick={() => {
            haptic.selection()
            onChange(option.id)
          }}
          className={cn(
            'min-h-11 shrink-0 rounded-full border px-3 py-2.5 text-xs font-medium transition-colors',
            value === option.id
              ? 'border-primary bg-primary text-primary-foreground'
              : 'border-border bg-card text-foreground hover:bg-muted',
          )}
        >
          {t(option.labelKey)}
        </button>
      ))}
    </div>
  )
}
