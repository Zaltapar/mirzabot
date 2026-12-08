import purchaseSuccessUrl from '../../assets/brand/purchase-success.webp'
import { cn } from '../../lib/cn'

interface PurchaseSuccessArtProps {
  /** Rendered edge length in px (the image is square). */
  size?: number
  className?: string
}

/**
 * Celebratory purchase-success illustration. Decorative only (aria-hidden):
 * the success copy next to it carries the meaning.
 */
export function PurchaseSuccessArt({ size = 96, className }: PurchaseSuccessArtProps) {
  return (
    <img
      src={purchaseSuccessUrl}
      width={size}
      height={size}
      loading="lazy"
      decoding="async"
      alt=""
      aria-hidden
      className={cn('h-auto max-w-full shrink-0 object-contain', className)}
      data-brand="purchase-success"
    />
  )
}
