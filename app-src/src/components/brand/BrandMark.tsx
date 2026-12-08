import appMarkUrl from '../../assets/brand/app-mark.webp'
import { cn } from '../../lib/cn'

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
 * Compact ZaltiVPN mark, rendered from the generated app icon.
 *
 * The icon is a dark shield with green signal arcs on a transparent ground, so
 * it sits on a light rounded tile: that keeps the shield readable in both the
 * light and the dark theme (the SVG it replaced followed currentColor instead).
 */
export function BrandMark({ size = 32, className, label }: BrandMarkProps) {
  return (
    <img
      src={appMarkUrl}
      width={size}
      height={size}
      loading="eager"
      decoding="async"
      alt={label ?? ''}
      role={label ? 'img' : undefined}
      aria-hidden={label ? undefined : true}
      className={cn(
        'shrink-0 rounded-lg bg-white object-contain p-0.5 ring-1 ring-black/5',
        className,
      )}
      data-brand="mark"
    />
  )
}
