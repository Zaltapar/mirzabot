import { cn } from '../../lib/cn'
import { ZLoopMotif } from './ZLoopMotif'

interface BrandMarkProps {
  /** Rendered edge length in px. */
  size?: number
  className?: string
  /**
   * Accessible name. Without it the mark is decorative: it is hidden from
   * assistive tech because the adjacent heading already names the screen.
   */
  label?: string
}

/**
 * Compact ZaltiVPN mark: the Z-loop motif (see ZLoopMotif) with fixed flat
 * lemon/orange fills and dark keylines, so it reads unchanged on white/card
 * in light theme and on charcoal in dark theme. No tile behind it.
 */
export function BrandMark({ size = 32, className, label }: BrandMarkProps) {
  return (
    <ZLoopMotif
      size={size}
      variant="mark"
      className={cn('shrink-0', className)}
      role={label ? 'img' : undefined}
      aria-label={label || undefined}
      aria-hidden={label ? undefined : true}
      data-brand="mark"
    />
  )
}
