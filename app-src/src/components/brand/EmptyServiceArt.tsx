import { cn } from '../../lib/cn'

interface EmptyServiceArtProps {
  /** Rendered edge length in px (the viewBox is square). */
  size?: number
  className?: string
}

/**
 * Friendly empty-state illustration: a phone with a shield badge and a
 * subtle signal. Purely decorative (aria-hidden), drawn with currentColor and
 * the primary/muted semantic tokens so it follows light and dark themes.
 */
export function EmptyServiceArt({ size = 112, className }: EmptyServiceArtProps) {
  return (
    <svg
      viewBox="0 0 120 120"
      width={size}
      height={size}
      className={cn('shrink-0', className)}
      fill="none"
      strokeWidth={2.5}
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden
      focusable="false"
      data-brand="empty-service"
    >
      {/* Soft halo */}
      <circle
        cx="60"
        cy="60"
        r="50"
        className="text-muted-foreground"
        fill="currentColor"
        opacity="0.06"
      />

      {/* Phone */}
      <rect x="38" y="26" width="44" height="70" rx="11" stroke="currentColor" />
      <rect
        x="44"
        y="34"
        width="32"
        height="52"
        rx="5"
        stroke="currentColor"
        strokeOpacity="0.25"
        strokeWidth={1.5}
      />
      <path d="M53 30.5h14" stroke="currentColor" strokeWidth={2} />
      <path d="M54 90.5h12" stroke="currentColor" strokeOpacity="0.5" strokeWidth={2} />

      {/* Faint rows on the screen */}
      <g className="text-muted-foreground" stroke="currentColor" strokeWidth={2}>
        <circle cx="52" cy="44" r="3.5" fill="currentColor" stroke="none" opacity="0.35" />
        <path d="M59 42.5h11" opacity="0.5" />
        <path d="M59 46.5h7" opacity="0.3" />
        <path d="M48 62h6" opacity="0.3" />
        <path d="M48 70h6" opacity="0.3" />
        <path d="M48 78h6" opacity="0.3" />
        <path d="M58 62h14" opacity="0.3" />
        <path d="M58 70h14" opacity="0.3" />
        <path d="M58 78h9" opacity="0.3" />
      </g>

      {/* Shield badge */}
      <g className="text-primary">
        <path
          d="M82 68l10 3.8V77c0 5.2-3.8 8.5-10 10-6.2-1.5-10-4.8-10-10v-5.2Z"
          fill="currentColor"
        />
        <path
          d="m77.8 77.4 2.8 2.8 5.8-6.5"
          className="text-primary-foreground"
          stroke="currentColor"
          strokeWidth={2.2}
        />
      </g>

      {/* Subtle signal */}
      <g className="text-primary" stroke="currentColor" strokeWidth={2.2}>
        <circle cx="92" cy="38" r="2" fill="currentColor" stroke="none" />
        <path d="M88 34a5.7 5.7 0 0 1 8 0" />
        <path d="M84 30a11.3 11.3 0 0 1 16 0" opacity="0.7" />
      </g>
    </svg>
  )
}
