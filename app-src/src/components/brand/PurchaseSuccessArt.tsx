import { cn } from '../../lib/cn'
import { ZLoopMotif } from './ZLoopMotif'

interface PurchaseSuccessArtProps {
  /** Rendered edge length in px (the motif is square). */
  size?: number
  className?: string
}

/**
 * Purchase-success motif: the simplified Z-loop in brand yellow/orange with
 * sparkle and bolt accents (owner decision O1). Decorative only
 * (aria-hidden): the success copy next to it carries the meaning.
 */
export function PurchaseSuccessArt({ size = 96, className }: PurchaseSuccessArtProps) {
  return (
    <ZLoopMotif
      size={size}
      variant="success"
      className={cn('h-auto max-w-full shrink-0 object-contain', className)}
      aria-hidden
      data-brand="purchase-success"
    />
  )
}
