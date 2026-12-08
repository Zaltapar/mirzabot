import { cn } from '../../lib/cn'

interface PurchaseSuccessArtProps {
  /** Rendered edge length in px (the viewBox is square). */
  size?: number
  className?: string
}

/**
 * Celebratory purchase-success art: a check badge with sparks and a small
 * shield. Decorative only (aria-hidden); the success copy next to it carries
 * the meaning. Uses currentColor plus the primary/muted semantic tokens so it
 * works in light and dark themes.
 */
export function PurchaseSuccessArt({ size = 96, className }: PurchaseSuccessArtProps) {
  return (
    <svg
      viewBox="0 0 120 120"
      width={size}
      height={size}
      className={cn('shrink-0', className)}
      fill="none"
      strokeWidth={3}
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden
      focusable="false"
      data-brand="purchase-success"
    >
      {/* Soft halo */}
      <circle
        cx="60"
        cy="60"
        r="52"
        className="text-muted-foreground"
        fill="currentColor"
        opacity="0.06"
      />

      {/* Sparks around the badge */}
      <g stroke="currentColor">
        <g className="text-primary">
          <path d="M56 21v-7" />
          <path d="m31 31-5-5" />
          <path d="m81 31 5-5" />
        </g>
        <g className="text-muted-foreground" opacity="0.7">
          <path d="M92 56h7" />
          <path d="M20 56h-7" />
          <path d="m31 81-5 5" />
        </g>
      </g>

      {/* Check badge */}
      <g className="text-primary">
        <circle cx="56" cy="56" r="28" fill="currentColor" />
        <path
          d="m44 56 9 9 17-19"
          className="text-primary-foreground"
          stroke="currentColor"
          strokeWidth={5.5}
        />
      </g>

      {/* Small shield with its own check */}
      <g className="text-primary">
        <path
          d="M88 74l9 3.5V83c0 5.5-4 9-9 10.5C83 92 79 88.5 79 83v-5.5Z"
          fill="currentColor"
          stroke="var(--background)"
          strokeWidth={3}
        />
        <path
          d="m84.5 83.4 2.4 2.4 5-5.6"
          className="text-primary-foreground"
          stroke="currentColor"
          strokeWidth={2}
        />
      </g>
    </svg>
  )
}
