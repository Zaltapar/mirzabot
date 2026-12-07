import {
  backButton,
  hapticFeedback,
  init,
  mainButton,
  miniApp,
  openLink as sdkOpenLink,
  openTelegramLink as sdkOpenTelegramLink,
  themeParams,
  viewport,
} from '@tma.js/sdk-react'

/**
 * Telegram host integration.
 *
 * Primary path: @tma.js/sdk-react (installed cleanly with React 19) mounts the
 * theme/viewport components and binds the --tg-theme-* / --tg-viewport-* CSS
 * variables. Fallback: the raw window.Telegram.WebApp that app/index.php loads,
 * used for old clients. In a normal browser every helper degrades to a no-op
 * and the CSS light/dark fallbacks from styles.css apply.
 */

type HapticImpact = 'light' | 'medium' | 'heavy' | 'rigid' | 'soft'
type HapticNotification = 'error' | 'success' | 'warning'

const THEME_KEYS = [
  'bg_color',
  'text_color',
  'hint_color',
  'link_color',
  'button_color',
  'button_text_color',
  'secondary_bg_color',
  'header_bg_color',
  'accent_text_color',
  'section_bg_color',
  'section_header_text_color',
  'section_separator_color',
  'subtitle_text_color',
  'destructive_text_color',
] as const

let sdkActive = false
let initPromise: Promise<void> | null = null
let rawThemeBound = false
let rawViewportBound = false

export function getWebApp() {
  return window.Telegram?.WebApp
}

export function isTelegram(): boolean {
  const wa = getWebApp()
  // Older desktop/web clients may leave platform empty while still providing
  // initData, so treat either signal as "inside Telegram".
  return Boolean(wa && (wa.initData || (wa.platform && wa.platform !== 'unknown')))
}

export function getInitData(): string {
  return getWebApp()?.initData ?? ''
}

export function getUser() {
  return getWebApp()?.initDataUnsafe?.user
}

function safe(run: () => void): void {
  try {
    run()
  } catch {
    // Unsupported on this Telegram client version; ignore.
  }
}

function applyRawTheme(): void {
  const wa = getWebApp()
  if (!wa) return
  const root = document.documentElement
  for (const key of THEME_KEYS) {
    const value = wa.themeParams[key]
    if (value) {
      root.style.setProperty(`--tg-theme-${key.replaceAll('_', '-')}`, value)
    }
  }
  if (wa.colorScheme) {
    root.dataset.tgColorScheme = wa.colorScheme
  }
}

function applyRawViewport(): void {
  const wa = getWebApp()
  if (!wa) return
  const style = document.documentElement.style
  style.setProperty('--tg-viewport-height', `${wa.viewportHeight}px`)
  style.setProperty('--tg-viewport-stable-height', `${wa.viewportStableHeight}px`)
  const safeArea = wa.safeAreaInset
  if (safeArea) {
    style.setProperty('--tg-viewport-safe-area-inset-top', `${safeArea.top}px`)
    style.setProperty('--tg-viewport-safe-area-inset-right', `${safeArea.right}px`)
    style.setProperty('--tg-viewport-safe-area-inset-bottom', `${safeArea.bottom}px`)
    style.setProperty('--tg-viewport-safe-area-inset-left', `${safeArea.left}px`)
  }
  const contentSafeArea = wa.contentSafeAreaInset
  if (contentSafeArea) {
    style.setProperty('--tg-viewport-content-safe-area-inset-top', `${contentSafeArea.top}px`)
    style.setProperty('--tg-viewport-content-safe-area-inset-right', `${contentSafeArea.right}px`)
    style.setProperty('--tg-viewport-content-safe-area-inset-bottom', `${contentSafeArea.bottom}px`)
    style.setProperty('--tg-viewport-content-safe-area-inset-left', `${contentSafeArea.left}px`)
  }
}

function bindRawThemeListener(): void {
  const wa = getWebApp()
  if (!wa || rawThemeBound) return
  rawThemeBound = true
  safe(() =>
    wa.onEvent('themeChanged', () => {
      applyRawTheme()
    }),
  )
}

function bindRawViewportListener(): void {
  const wa = getWebApp()
  if (!wa || rawViewportBound) return
  rawViewportBound = true
  safe(() =>
    wa.onEvent('viewportChanged', () => {
      applyRawViewport()
    }),
  )
}

/**
 * Initialises the host once. Safe to call before render; never throws.
 * Returns a promise resolving when the host (or fallback) is ready.
 */
export function initTelegram(): Promise<void> {
  if (initPromise) return initPromise

  initPromise = (async () => {
    const wa = getWebApp()
    if (!wa) return // Plain browser: CSS fallbacks only.

    if (!isTelegram()) {
      // telegram-web-app.js loaded outside Telegram: keep the CSS fallback.
      return
    }

    try {
      init()

      // Theme first: bindCssVars keeps --tg-theme-* in sync from now on.
      let themeBound = false
      try {
        await themeParams.mount()
        themeParams.bindCssVars()
        themeBound = true
      } catch {
        applyRawTheme()
      }

      try {
        await miniApp.mount()
      } catch {
        // ready()/expand() below still work through the raw WebApp.
      }

      // Never block the Telegram loading spinner on viewport.mount(): it can
      // wait for a native viewport_changed event that old clients never send.
      safe(() => miniApp.ready())
      safe(() => wa.ready())
      safe(() => wa.expand())

      sdkActive = true
      document.documentElement.dataset.tgColorScheme = wa.colorScheme
      safe(() =>
        wa.onEvent('themeChanged', () => {
          document.documentElement.dataset.tgColorScheme = wa.colorScheme
        }),
      )
      if (!themeBound) bindRawThemeListener()

      await Promise.allSettled([backButton.mount(), mainButton.mount()])

      void viewport
        .mount()
        .then(() => {
          viewport.bindCssVars()
        })
        .catch(() => {
          applyRawViewport()
          bindRawViewportListener()
        })
    } catch {
      sdkActive = false
      applyRawTheme()
      applyRawViewport()
      bindRawThemeListener()
      bindRawViewportListener()
      safe(() => wa.ready())
      safe(() => wa.expand())
    }
  })()

  return initPromise
}

/**
 * Shows the Telegram BackButton and wires it to `handler`.
 * Returns a cleanup that hides the button again.
 */
export function showBackButton(handler: () => void): () => void {
  if (sdkActive) {
    try {
      const off = backButton.onClick(handler)
      backButton.show()
      return () => {
        off()
        safe(() => backButton.hide())
      }
    } catch {
      // Fall through to the raw WebApp.
    }
  }

  const button = getWebApp()?.BackButton
  if (!button) return () => {}

  safe(() => {
    button.onClick(handler)
    button.show()
  })
  return () =>
    safe(() => {
      button.offClick(handler)
      button.hide()
    })
}

export function hideBackButton(): void {
  if (sdkActive) {
    safe(() => backButton.hide())
    return
  }
  safe(() => getWebApp()?.BackButton.hide())
}

export interface MainButtonOptions {
  text: string
  onClick: () => void
  enabled?: boolean
  progress?: boolean
}

/**
 * Shows the Telegram MainButton. Returns a cleanup that hides it.
 */
export function showMainButton({
  text,
  onClick,
  enabled = true,
  progress = false,
}: MainButtonOptions): () => void {
  if (sdkActive) {
    try {
      mainButton.setText(text)
      if (enabled) mainButton.enable()
      else mainButton.disable()
      if (progress) mainButton.showLoader()
      else mainButton.hideLoader()
      const off = mainButton.onClick(onClick)
      mainButton.show()
      return () => {
        off()
        safe(() => mainButton.hide())
      }
    } catch {
      // Fall through to the raw WebApp.
    }
  }

  const button = getWebApp()?.MainButton
  if (!button) return () => {}

  safe(() => {
    button.setText(text)
    if (enabled) button.enable()
    else button.disable()
    if (progress) button.showProgress()
    else button.hideProgress()
    button.onClick(onClick)
    button.show()
  })
  return () =>
    safe(() => {
      button.offClick(onClick)
      button.hide()
    })
}

export function hideMainButton(): void {
  if (sdkActive) {
    safe(() => mainButton.hide())
    return
  }
  safe(() => getWebApp()?.MainButton.hide())
}

/**
 * Temporarily blocks Telegram's vertical swipe gesture (which minimises the
 * mini app) while a custom pull-to-refresh gesture runs. Old clients without
 * the method simply keep their default behaviour.
 */
export function setVerticalSwipesEnabled(enabled: boolean): void {
  const webApp = getWebApp()
  if (!webApp) return
  if (enabled) {
    safe(() => webApp.enableVerticalSwipes?.())
  } else {
    safe(() => webApp.disableVerticalSwipes?.())
  }
}

export function setMainButtonProgress(visible: boolean): void {
  if (sdkActive) {
    safe(() => (visible ? mainButton.showLoader() : mainButton.hideLoader()))
    return
  }
  const button = getWebApp()?.MainButton
  if (!button) return
  safe(() => (visible ? button.showProgress() : button.hideProgress()))
}

export const haptic = {
  impact(style: HapticImpact = 'light'): void {
    if (sdkActive) {
      try {
        hapticFeedback.impactOccurred(style)
        return
      } catch {
        // Fall through.
      }
    }
    safe(() => getWebApp()?.HapticFeedback.impactOccurred(style))
  },
  notification(type: HapticNotification = 'success'): void {
    if (sdkActive) {
      try {
        hapticFeedback.notificationOccurred(type)
        return
      } catch {
        // Fall through.
      }
    }
    safe(() => getWebApp()?.HapticFeedback.notificationOccurred(type))
  },
  selection(): void {
    if (sdkActive) {
      try {
        hapticFeedback.selectionChanged()
        return
      } catch {
        // Fall through.
      }
    }
    safe(() => getWebApp()?.HapticFeedback.selectionChanged())
  },
}

/**
 * Opens an external URL outside the WebView (in-app browser on Telegram).
 * The WebView itself is never navigated away from the mini app.
 */
export function openLink(url: string): void {
  if (!url) return
  if (sdkActive) {
    try {
      sdkOpenLink(url)
      return
    } catch {
      // Fall through to the raw WebApp.
    }
  }
  const webApp = getWebApp()
  const rawOpenLink = webApp?.openLink
  if (webApp && rawOpenLink) {
    let opened = false
    safe(() => {
      rawOpenLink.call(webApp, url)
      opened = true
    })
    if (opened) return
  }
  window.open(url, '_blank', 'noopener,noreferrer')
}

/** Opens a t.me link, preferring Telegram's own deep-link handling. */
export function openTelegramLink(url: string): void {
  if (!url) return
  if (sdkActive) {
    try {
      sdkOpenTelegramLink(url)
      return
    } catch {
      // Fall through to the raw WebApp.
    }
  }
  const webApp = getWebApp()
  const rawOpenTelegramLink = webApp?.openTelegramLink
  if (webApp && rawOpenTelegramLink) {
    let opened = false
    safe(() => {
      rawOpenTelegramLink.call(webApp, url)
      opened = true
    })
    if (opened) return
  }
  openLink(url)
}

/**
 * Calls `handler` when the mini app becomes visible again, e.g. after the
 * user returns from a payment gateway or the bot chat. Returns a cleanup.
 */
export function onResume(handler: () => void): () => void {
  const webApp = getWebApp()
  let activatedBound = false
  if (webApp) {
    safe(() => {
      webApp.onEvent('activated', handler)
      activatedBound = true
    })
  }
  const onVisibility = () => {
    if (document.visibilityState === 'visible') handler()
  }
  document.addEventListener('visibilitychange', onVisibility)
  window.addEventListener('focus', handler)
  return () => {
    if (webApp && activatedBound) safe(() => webApp.offEvent('activated', handler))
    document.removeEventListener('visibilitychange', onVisibility)
    window.removeEventListener('focus', handler)
  }
}
