import { useEffect, useRef, useState } from 'react'

import { setVerticalSwipesEnabled } from './telegram'

interface PullToRefreshOptions {
  /** Runs when the user releases past the threshold. */
  onRefresh: () => Promise<unknown>
  disabled?: boolean
}

export const PULL_THRESHOLD = 64
const MAX_PULL = 104
const RESISTANCE = 0.5

/**
 * Touch pull-to-refresh for a scroll container. Only engages at the top of the
 * page. Telegram's vertical swipe (which minimises the mini app) is disabled as
 * soon as a downward pull engages - not after release - and restored when the
 * gesture ends, the refresh settles or the screen unmounts.
 */
export function usePullToRefresh<T extends HTMLElement>({
  onRefresh,
  disabled = false,
}: PullToRefreshOptions) {
  const ref = useRef<T | null>(null)
  const [pull, setPull] = useState(0)
  const [refreshing, setRefreshing] = useState(false)

  const onRefreshRef = useRef(onRefresh)
  onRefreshRef.current = onRefresh
  const pullRef = useRef(0)
  const refreshingRef = useRef(false)

  useEffect(() => {
    const element = ref.current
    if (!element || disabled) return

    let startY: number | null = null
    let swipesLocked = false

    const lockSwipes = () => {
      if (swipesLocked) return
      swipesLocked = true
      setVerticalSwipesEnabled(false)
    }

    const unlockSwipes = () => {
      if (!swipesLocked) return
      swipesLocked = false
      setVerticalSwipesEnabled(true)
    }

    const setPullValue = (value: number) => {
      pullRef.current = value
      setPull(value)
    }

    const runRefresh = async () => {
      if (refreshingRef.current) return
      refreshingRef.current = true
      setRefreshing(true)
      setPullValue(0)
      lockSwipes()
      try {
        await onRefreshRef.current()
      } finally {
        unlockSwipes()
        refreshingRef.current = false
        setRefreshing(false)
      }
    }

    const onTouchStart = (event: TouchEvent) => {
      if (refreshingRef.current || event.touches.length !== 1) return
      if (window.scrollY > 0) return
      startY = event.touches[0].clientY
    }

    const onTouchMove = (event: TouchEvent) => {
      if (startY === null || refreshingRef.current) return
      const delta = event.touches[0].clientY - startY
      if (delta <= 0 || window.scrollY > 0) {
        if (pullRef.current) setPullValue(0)
        if (window.scrollY > 0) startY = null
        return
      }
      // Prevent the browser/Telegram rubber-band while the finger drags down,
      // and lock Telegram's vertical swipe before it can take over the gesture.
      if (event.cancelable && delta > 8) event.preventDefault()
      if (delta > 8) lockSwipes()
      setPullValue(Math.min(MAX_PULL, delta * RESISTANCE))
    }

    const onTouchEnd = () => {
      if (startY === null) return
      startY = null
      if (pullRef.current >= PULL_THRESHOLD && !refreshingRef.current) {
        void runRefresh()
      } else {
        setPullValue(0)
        unlockSwipes()
      }
    }

    const onTouchCancel = () => {
      startY = null
      setPullValue(0)
      unlockSwipes()
    }

    element.addEventListener('touchstart', onTouchStart, { passive: true })
    element.addEventListener('touchmove', onTouchMove, { passive: false })
    element.addEventListener('touchend', onTouchEnd, { passive: true })
    element.addEventListener('touchcancel', onTouchCancel, { passive: true })

    return () => {
      element.removeEventListener('touchstart', onTouchStart)
      element.removeEventListener('touchmove', onTouchMove)
      element.removeEventListener('touchend', onTouchEnd)
      element.removeEventListener('touchcancel', onTouchCancel)
      unlockSwipes()
    }
  }, [disabled])

  return { ref, pull, refreshing, threshold: PULL_THRESHOLD }
}
