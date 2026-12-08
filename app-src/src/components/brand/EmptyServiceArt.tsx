import emptyServiceUrl from '../../assets/brand/empty-service.webp'
import { cn } from '../../lib/cn'

interface EmptyServiceArtProps {
  /** Rendered edge length in px (the image is square). */
  size?: number
  className?: string
}

/**
 * Friendly empty-state illustration: a phone with a shield badge and a subtle
 * signal. Purely decorative (aria-hidden), so the empty-state copy carries the
 * meaning on its own.
 */
export function EmptyServiceArt({ size = 160, className }: EmptyServiceArtProps) {
  return (
    <img
      src={emptyServiceUrl}
      width={size}
      height={size}
      loading="lazy"
      decoding="async"
      alt=""
      aria-hidden
      className={cn('h-auto max-w-full shrink-0 object-contain', className)}
      data-brand="empty-service"
    />
  )
}
