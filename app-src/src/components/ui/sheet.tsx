import { X } from 'lucide-react'
import { useEffect, useId, useRef, type KeyboardEvent, type ReactNode } from 'react'
import { createPortal } from 'react-dom'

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

const FOCUSABLE_SELECTOR =
  'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'

/** Focusable descendants of `root` in DOM order, skipping hidden ones. */
function focusableWithin(root: HTMLElement): HTMLElement[] {
  return Array.from(root.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR)).filter(
    (element) =>
      element.getAttribute('aria-hidden') !== 'true' && element.getClientRects().length > 0,
  )
}

/**
 * Every open sheet, in mount order. Only the last one handles Escape and the
 * page scroll lock is released when the last one closes, so nested sheets
 * (checkout -> top-up) never close together or leave the body locked.
 */
const openSheets: symbol[] = []
let savedBodyOverflow: string | null = null

/**
 * Bottom sheet used for the checkout, top-up and help flows. RTL-safe (no
 * physical left/right utilities), scroll-locked while open, closable by
 * backdrop, close button or Escape, and rendered into document.body so it
 * never inherits layout or text styles from the control that opened it.
 * Focus moves into the sheet on open, is trapped inside it, and returns to
 * the trigger on close.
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
  const titleId = useId()
  const panelRef = useRef<HTMLDivElement>(null)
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
    const onKeyDown = (event: globalThis.KeyboardEvent) => {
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

  // Move focus into the sheet on open and give it back to the trigger on close.
  useEffect(() => {
    if (!open) return
    const trigger = document.activeElement instanceof HTMLElement ? document.activeElement : null
    const panel = panelRef.current
    if (panel) {
      const first = focusableWithin(panel)[0]
      ;(first ?? panel).focus()
    }
    return () => {
      if (trigger && trigger.isConnected) trigger.focus()
    }
  }, [open])

  // Keep Tab and Shift+Tab cycling inside the sheet. Events bubbling from a
  // nested (portaled) sheet are ignored because they are not inside this panel.
  const onPanelKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    if (event.key !== 'Tab') return
    const panel = panelRef.current
    if (!panel) return
    if (!(event.target instanceof Node) || !panel.contains(event.target)) return
    const items = focusableWithin(panel)
    if (items.length === 0) {
      event.preventDefault()
      panel.focus()
      return
    }
    const first = items[0]
    const last = items[items.length - 1]
    const active = document.activeElement
    if (event.shiftKey) {
      if (active === first || !panel.contains(active)) {
        event.preventDefault()
        last.focus()
      }
    } else if (active === last || !panel.contains(active)) {
      event.preventDefault()
      first.focus()
    }
  }

  // The Telegram back button closes the topmost sheet before the page handler.
  useBackHandler(
    () => {
      if (canCloseRef.current) closeRef.current()
    },
    { enabled: open, priority: BACK_PRIORITY_SHEET },
  )

  if (!open) return null

  return createPortal(
    <div
      className="fixed inset-0 z-50 flex flex-col justify-end"
      role="dialog"
      aria-modal="true"
      aria-labelledby={title != null ? titleId : undefined}
    >
      <button
        type="button"
        tabIndex={-1}
        aria-hidden="true"
        aria-label={t('common.close')}
        aria-disabled={!canClose || undefined}
        onMouseDown={(event) => event.preventDefault()}
        onClick={() => {
          if (canClose) onClose()
        }}
        className={cn(
          'absolute inset-0 bg-black/50',
          canClose ? 'cursor-default' : 'cursor-not-allowed',
        )}
      />
      <div
        ref={panelRef}
        tabIndex={-1}
        onKeyDown={onPanelKeyDown}
        className={cn(
          'animate-sheet-in relative max-h-[88dvh] w-full overflow-y-auto rounded-t-3xl border-t border-border bg-card pb-safe text-card-foreground shadow-2xl focus:outline-none',
          className,
        )}
      >
        <div className="sticky top-0 z-10 flex items-start justify-between gap-3 border-b border-border bg-card/95 px-4 py-3 backdrop-blur">
          <div className="min-w-0">
            {title != null ? (
              <p id={titleId} className="truncate text-base font-semibold">
                {title}
              </p>
            ) : null}
            {description ? (
              <p className="mt-0.5 truncate text-xs text-muted-foreground">{description}</p>
            ) : null}
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={!canClose}
            aria-label={t('common.close')}
            className="-me-1 flex size-11 shrink-0 items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground disabled:pointer-events-none disabled:opacity-40"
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
    </div>,
    document.body,
  )
}
