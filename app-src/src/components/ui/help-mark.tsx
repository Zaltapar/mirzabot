import { CircleHelp } from 'lucide-react'
import { useState, type ReactNode } from 'react'

import { cn } from '../../lib/cn'
import { Sheet } from './sheet'

interface HelpMarkProps {
  /** Accessible name for the icon-only trigger, e.g. "Help: Balance". */
  label: string
  /** Title shown at the top of the explanation sheet. */
  title: string
  children: ReactNode
  className?: string
}

/**
 * Small circular "?" button that opens a contextual explanation in the shared
 * bottom sheet. The sheet is RTL-safe and closes on the backdrop, Escape or the
 * Telegram BackButton (the Sheet registers as the topmost back handler), so a
 * help mark never navigates the page away.
 */
export function HelpMark({ label, title, children, className }: HelpMarkProps) {
  const [open, setOpen] = useState(false)

  return (
    <>
      <button
        type="button"
        aria-label={label}
        aria-haspopup="dialog"
        aria-expanded={open}
        onClick={(event) => {
          // Reusable inside rows/cards: never trigger the surrounding control.
          event.stopPropagation()
          setOpen(true)
        }}
        className={cn(
          'relative inline-flex size-5 shrink-0 items-center justify-center rounded-full border border-border bg-background text-muted-foreground transition-colors after:absolute after:-inset-1 after:content-[""] hover:bg-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
          className,
        )}
      >
        <CircleHelp className="size-3.5" aria-hidden />
      </button>
      {open ? (
        <Sheet open onClose={() => setOpen(false)} title={title}>
          <div className="space-y-2 text-xs leading-6 text-muted-foreground">{children}</div>
        </Sheet>
      ) : null}
    </>
  )
}
