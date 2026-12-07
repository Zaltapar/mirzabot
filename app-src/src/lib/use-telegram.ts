import { useEffect, useRef } from 'react'

import { showBackButton, showMainButton, type MainButtonOptions } from './telegram'

/** Shows the native Telegram BackButton for as long as the component is mounted. */
export function useBackButton(handler: () => void, enabled = true): void {
  const handlerRef = useRef(handler)
  handlerRef.current = handler

  useEffect(() => {
    if (!enabled) return
    return showBackButton(() => handlerRef.current())
  }, [enabled])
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
