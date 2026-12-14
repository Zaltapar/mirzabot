import { cn } from '../../lib/cn'
import { ZLoopMotif } from './ZLoopMotif'

interface EmptyServiceArtProps {
  /** Rendered edge length in px (the motif is square). */
  size?: number
  className?: string
}

/**
 * Empty-state motif: the simplified Z-loop in brand yellow/orange with sparse
 * sparkle accents (owner decision O1 — a brand motif, not a character).
 * Purely decorative (aria-hidden), so the empty-state copy carries the
 * meaning on its own.
 */
export function EmptyServiceArt({ size = 160, className }: EmptyServiceArtProps) {
  return (
    <ZLoopMotif
      size={size}
      variant="empty"
      className={cn('h-auto max-w-full shrink-0 object-contain', className)}
      aria-hidden
      data-brand="empty-service"
    />
  )
}
