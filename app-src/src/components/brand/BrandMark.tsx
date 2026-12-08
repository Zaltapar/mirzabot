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
 * Compact Mirza mark: a rounded shield holding two signal arcs.
 *
 * The shield follows `currentColor`, the arcs use the primary accent, so the
 * mark adapts to light/dark and to Telegram's host palette without gradients
 * or filters.
 */
export function BrandMark({ size = 28, className, label }: BrandMarkProps) {
  return (
    <svg
      viewBox="0 0 32 32"
      width={size}
      height={size}
      className={cn('shrink-0', className)}
      fill="none"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
      role={label ? 'img' : undefined}
      aria-label={label}
      aria-hidden={label ? undefined : true}
      focusable="false"
      data-brand="mark"
    >
      <path
        d="M16 3.2 26.4 7v7.2c0 6.4-4.2 10.6-10.4 12.4C9.8 24.8 5.6 20.6 5.6 14.2V7Z"
        stroke="currentColor"
      />
      <g className="text-primary" stroke="currentColor">
        <circle cx="16" cy="20.4" r="1.7" fill="currentColor" stroke="none" />
        <path d="M12.2 16.6a5.4 5.4 0 0 1 7.6 0" />
        <path d="M9.2 13.6a9.6 9.6 0 0 1 13.6 0" />
      </g>
    </svg>
  )
}
