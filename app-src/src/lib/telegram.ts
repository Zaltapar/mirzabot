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
 * theme/viewport components. The --tg-viewport-* CSS variables stay bound by
 * the SDK; the --tg-theme-* colors are only a pre-resolution fallback, because
 * the app resolves its own light/dark palette (see theme.tsx). Fallback: the
 * raw window.Telegram.WebApp that app/index.php loads, used for old clients.
 * In a normal browser every helper degrades to a no-op and the CSS light/dark
 * fallbacks from styles.css apply.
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

const TG_THEME_VAR_PREFIX = '--tg-theme-'

type ThemeKey = (typeof THEME_KEYS)[number]

/** Chrome color methods are optional: older clients do not implement them. */
type ChromeWebApp = NonNullable<NonNullable<Window['Telegram']>['WebApp']> & {
  setHeaderColor?: (color: string) => void
  setBackgroundColor?: (color: string) => void
  setBottomBarColor?: (color: string) => void
}

let sdkActive = false
let initPromise: Promise<void> | null = null
let rawThemeBound = false
let rawViewportBound = false

// Telegram's host palette is only a fallback until the app resolves its own
// light/dark theme. Once theme.tsx disables it, it stays disabled for the
// session so html.light / html.dark in styles.css is authoritative.
let themeFallbackEnabled = true
let hostThemeParams: Partial<Record<ThemeKey, string>> = {}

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

function readHostThemeParams(): Partial<Record<ThemeKey, string>> {
  const wa = getWebApp()
  const params: Partial<Record<ThemeKey, string>> = {}
  if (!wa) return params
  for (const key of THEME_KEYS) {
    const value = wa.themeParams?.[key]
    if (value) params[key] = value
  }
  return params
}

function clearInlineThemeVars(): void {
  const style = document.documentElement.style
  // Iterate backwards: removeProperty shifts the remaining indices.
  for (let index = style.length - 1; index >= 0; index -= 1) {
    const name = style.item(index)
    if (name?.startsWith(TG_THEME_VAR_PREFIX)) style.removeProperty(name)
  }
}

function writeInlineThemeVars(params: Partial<Record<ThemeKey, string>>): void {
  const root = document.documentElement
  for (const [key, value] of Object.entries(params)) {
    if (value) root.style.setProperty(`${TG_THEME_VAR_PREFIX}${key.replaceAll('_', '-')}`, value)
  }
}

/**
 * Keeps Telegram's inline --tg-theme-* colors only as a pre-resolution
 * fallback. theme.tsx disables this as soon as a resolved light/dark theme is
 * active, because inline custom properties beat the html.light / html.dark
 * palette in styles.css.
 */
export function applyTelegramThemeFallback(enabled: boolean): void {
  themeFallbackEnabled = enabled
  if (enabled) writeInlineThemeVars(hostThemeParams)
  else clearInlineThemeVars()
}

function handleHostThemeChanged(): void {
  hostThemeParams = readHostThemeParams()
  const colorScheme = getWebApp()?.colorScheme
  if (colorScheme) document.documentElement.dataset.tgColorScheme = colorScheme
  applyTelegramThemeFallback(themeFallbackEnabled)
}

/**
 * Points Telegram's header/background/bottom bar at the app's resolved
 * background color. Accepts an explicit color or reads the computed
 * --background. No-op in a plain browser or on clients without the methods.
 */
export function syncTelegramChrome(color?: string): void {
  const wa = getWebApp() as ChromeWebApp | undefined
  if (!wa) return
  const background =
    color?.trim() ||
    getComputedStyle(document.documentElement).getPropertyValue('--background').trim()
  if (!background) return
  // Telegram expects #RRGGBB (setHeaderColor also accepts bg_color /
  // secondary_bg_color). The styles.css palette tokens are hex; clients reject
  // anything else and safe() keeps that from breaking the app.
  safe(() => wa.setHeaderColor?.(background))
  safe(() => wa.setBackgroundColor?.(background))
  safe(() => wa.setBottomBarColor?.(background))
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
  safe(() => wa.onEvent('themeChanged', handleHostThemeChanged))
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

      // Theme first: keep the SDK state mounted, but do not bind its CSS vars
      // for colors - inline --tg-theme-* values would override the resolved
      // light/dark palette from styles.css. The raw host params are kept only
      // as a pre-resolution fallback.
      hostThemeParams = readHostThemeParams()
      try {
        await themeParams.mount()
      } catch {
        // Raw WebApp params captured above remain the fallback.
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
      if (wa.colorScheme) document.documentElement.dataset.tgColorScheme = wa.colorScheme
      bindRawThemeListener()
      applyTelegramThemeFallback(themeFallbackEnabled)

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

      // applyTheme() may have run before the host was ready to accept colors.
      syncTelegramChrome()
    } catch {
      sdkActive = false
      hostThemeParams = readHostThemeParams()
      applyTelegramThemeFallback(themeFallbackEnabled)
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
  const rootStyle = getComputedStyle(document.documentElement)
  const mainBg = rootStyle.getPropertyValue('--primary').trim()
  const mainFg = rootStyle.getPropertyValue('--primary-foreground').trim()
  if (sdkActive) {
    try {
      mainButton.setText(text)
      if (enabled) mainButton.enable()
      else mainButton.disable()
      if (progress) mainButton.showLoader()
      else mainButton.hideLoader()
      const off = mainButton.onClick(onClick)
      safe(() => mainButton.setParams({ bgColor: mainBg as `#${string}`, textColor: mainFg as `#${string}` }))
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
    button.setParams?.({ color: mainBg, text_color: mainFg })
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

/**
 * Opens a payment-gateway URL. Inside Telegram the gateway opens in the
 * in-app browser (`openLink`); in a normal browser it navigates the current
 * tab so the payer simply returns to the app afterward (the balance is
 * credited server-side and the stored token survives the round trip).
 */
export function openPaymentUrl(url: string): void {
  if (!url) return
  if (isTelegram()) {
    openLink(url)
    return
  }
  // Browser arm: only an absolute https: gateway URL may navigate the current
  // tab. A malformed or hostile value (javascript:, data:, relative, or a
  // plain http: URL) must never execute in-page or navigate the app.
  if (!/^https:\/\//.test(url)) return
  window.location.href = url
}

/**
 * Opens a t.me link, preferring Telegram's own deep-link handling. In a
 * normal browser the shim cannot reach Telegram, so open the link directly
 * in a new tab instead of relying on the WebApp fallback.
 */
export function openTelegramLink(url: string): void {
  if (!url) return
  if (!isTelegram()) {
    // Browser arm: only an absolute https: t.me/telegram.me deep link may open.
    // A malformed or corrupted value (javascript:, a relative URL, or a
    // cached localStorage bot link that no longer points at Telegram) must
    // never open an attacker-controlled origin in a new tab.
    if (!/^https:\/\/(t\.me|telegram\.me)\/\S*$/i.test(url)) return
    window.open(url, '_blank', 'noopener,noreferrer')
    return
  }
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
 * Closes the mini app, e.g. after a card order that continues in the bot
 * chat. Returns true when the host exposed close() and the call went through;
 * false in a plain browser or an old client, so the caller can fall back to an
 * in-app link or instruction. The 7.6+ return-back option is deliberately
 * not used (it would reopen this app on the way back).
 */
export function closeApp(): boolean {
  const webApp = getWebApp()
  if (!webApp || typeof webApp.close !== 'function') return false
  let closed = false
  safe(() => {
    webApp.close()
    closed = true
  })
  return closed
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
