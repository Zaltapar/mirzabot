import { cn } from '../../lib/cn'
import { formatToman } from '../../lib/format'
import { useI18n } from '../../lib/i18n'

interface AmountProps {
  value: number | string
  showUnit?: boolean
  className?: string
}

/** Integer Toman amount: Persian digits in fa, Latin digits in en. */
export function Amount({ value, showUnit = true, className }: AmountProps) {
  const { t, lang } = useI18n()
  return (
    <span className={cn('tabular-nums', className)}>
      {formatToman(value, lang)}
      {showUnit ? (
        <span className="ms-1 text-xs font-normal text-muted-foreground">{t('common.toman')}</span>
      ) : null}
    </span>
  )
}
