import { useEffect, useRef } from 'react'

import { showBackButton } from './telegram'

/** Shows the native Telegram BackButton for as long as the component is mounted. */
export function useBackButton(handler: () => void, enabled = true): void {
  const handlerRef = useRef(handler)
  handlerRef.current = handler

  useEffect(() => {
    if (!enabled) return
    return showBackButton(() => handlerRef.current())
  }, [enabled])
}
