import { useEffect, useRef } from 'react'

import { showBackButton, showMainButton, type MainButtonOptions } from './telegram'

/** Page-level back handlers sit below any open sheet. */
export const BACK_PRIORITY_PAGE = 1
/** Sheets always win over the page behind them, newest sheet first. */
export const BACK_PRIORITY_SHEET = 2

interface BackEntry {
  id: symbol
  handler: () => void
  priority: number
}

/**
 * One physical Telegram BackButton shared by every mounted handler. Entries are
 * ordered by priority (and LIFO inside a priority), so the topmost sheet closes
 * before the page navigates.
 */
const backStack: BackEntry[] = []
let detachBackButton: (() => void) | null = null

function syncBackButton(): void {
  if (backStack.length === 0) {
    detachBackButton?.()
    detachBackButton = null
    return
  }
  if (detachBackButton) return
  detachBackButton = showBackButton(() => {
    backStack[backStack.length - 1]?.handler()
  })
}

function pushBackHandler(handler: () => void, priority: number): () => void {
  const entry: BackEntry = { id: Symbol('back'), handler, priority }
  // Insert after the last entry of equal or lower priority so higher priority
  // stays on top and equal priorities behave like a stack.
  let index = backStack.length
  while (index > 0 && backStack[index - 1].priority > priority) index -= 1
  backStack.splice(index, 0, entry)
  syncBackButton()
  return () => {
    const at = backStack.findIndex((item) => item.id === entry.id)
    if (at !== -1) backStack.splice(at, 1)
    syncBackButton()
  }
}

interface BackHandlerOptions {
  enabled?: boolean
  priority?: number
}

/** Registers a handler for Telegram's BackButton while mounted and enabled. */
export function useBackHandler(
  handler: () => void,
  { enabled = true, priority = BACK_PRIORITY_PAGE }: BackHandlerOptions = {},
): void {
  const handlerRef = useRef(handler)
  handlerRef.current = handler

  useEffect(() => {
    if (!enabled) return
    return pushBackHandler(() => handlerRef.current(), priority)
  }, [enabled, priority])
}

/** Shows the native Telegram BackButton for as long as the component is mounted. */
export function useBackButton(handler: () => void, enabled = true): void {
  useBackHandler(handler, { enabled })
}

/**
 * Shows the native Telegram MainButton while `options` is non-null and
 * `enabled` is true. The click handler always sees the latest render's state.
 */
export function useMainButton(options: MainButtonOptions | null, enabled = true): void {
  const handlerRef = useRef<() => void>(() => {})
  handlerRef.current = options?.onClick ?? (() => {})

  const text = options?.text ?? ''
  const buttonEnabled = options?.enabled ?? true
  const progress = options?.progress ?? false
  const visible = enabled && options !== null

  useEffect(() => {
    if (!visible) return
    return showMainButton({
      text,
      onClick: () => handlerRef.current(),
      enabled: buttonEnabled,
      progress,
    })
  }, [visible, text, buttonEnabled, progress])
}
