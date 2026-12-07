import { X } from 'lucide-react'
import { useEffect, useRef, type ReactNode } from 'react'

import { cn } from '../../lib/cn'
import { useI18n } from '../../lib/i18n'
import { BACK_PRIORITY_SHEET, useBackHandler } from '../../lib/use-telegram'

interface SheetProps {
  open: boolean
  onClose: () => void
  /**
   * When false every close path (X, backdrop, Escape, Telegram BackButton) is
   * blocked, e.g. while a payment mutation is in flight.
   */
  canClose?: boolean
  title?: ReactNode
  description?: ReactNode
  children: ReactNode
  footer?: ReactNode
  className?: string
}

/**
 * Every open sheet, in mount order. Only the last one handles Escape and the
 * page scroll lock is released when the last one closes, so nested sheets
 * (checkout -> top-up) never close together or leave the body locked.
 */
const openSheets: symbol[] = []
let savedBodyOverflow: string | null = null

/**
 * Bottom sheet used for the checkout and top-up flows. RTL-safe (no physical
 * left/right utilities), scroll-locked while open and closable by backdrop,
 * close button or Escape.
 */
export function Sheet({
  open,
  onClose,
  canClose = true,
  title,
  description,
  children,
  footer,
  className,
}: SheetProps) {
  const { t } = useI18n()
  const closeRef = useRef(onClose)
  closeRef.current = onClose
  const canCloseRef = useRef(canClose)
  canCloseRef.current = canClose

  useEffect(() => {
    if (!open) return
    const id = Symbol('sheet')
    openSheets.push(id)
    if (openSheets.length === 1) {
      savedBodyOverflow = document.body.style.overflow
      document.body.style.overflow = 'hidden'
    }
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return
      if (openSheets[openSheets.length - 1] !== id) return
      if (!canCloseRef.current) return
      event.preventDefault()
      closeRef.current()
    }
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('keydown', onKeyDown)
      const at = openSheets.indexOf(id)
      if (at !== -1) openSheets.splice(at, 1)
      if (openSheets.length === 0) {
        document.body.style.overflow = savedBodyOverflow ?? ''
        savedBodyOverflow = null
      }
    }
  }, [open])

  // The Telegram back button closes the topmost sheet before the page handler.
  useBackHandler(
    () => {
      if (canCloseRef.current) closeRef.current()
    },
    { enabled: open, priority: BACK_PRIORITY_SHEET },
  )

  if (!open) return null

  return (
    <div className="fixed inset-0 z-50 flex flex-col justify-end" role="dialog" aria-modal="true">
      <button
        type="button"
        aria-label={t('common.close')}
        aria-disabled={!canClose || undefined}
        onClick={() => {
          if (canClose) onClose()
        }}
        className={cn(
          'absolute inset-0 bg-black/50',
          canClose ? 'cursor-default' : 'cursor-not-allowed',
        )}
      />
      <div
        className={cn(
          'animate-sheet-in relative max-h-[88dvh] w-full overflow-y-auto rounded-t-3xl border-t border-border bg-card pb-safe text-card-foreground shadow-2xl',
          className,
        )}
      >
        <div className="sticky top-0 z-10 flex items-start justify-between gap-3 border-b border-border bg-card/95 px-4 py-3 backdrop-blur">
          <div className="min-w-0">
            {title ? <p className="truncate text-base font-semibold">{title}</p> : null}
            {description ? (
              <p className="mt-0.5 truncate text-xs text-muted-foreground">{description}</p>
            ) : null}
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={!canClose}
            aria-label={t('common.close')}
            className="-me-1 flex size-8 shrink-0 items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground disabled:pointer-events-none disabled:opacity-40"
          >
            <X className="size-5" aria-hidden />
          </button>
        </div>
        <div className="px-4 py-4">{children}</div>
        {footer ? (
          <div className="sticky bottom-0 border-t border-border bg-card/95 px-4 py-3 backdrop-blur">
            {footer}
          </div>
        ) : null}
      </div>
    </div>
  )
}
