import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useLayoutEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react'

import { applyTelegramThemeFallback, syncTelegramChrome } from './telegram'

/**
 * App theme preference.
 *
 * `auto` is the default: dark from 21:00 until 07:00 in the user's local
 * timezone and light for the rest of the day. `light` and `dark` are explicit
 * user overrides that always win over the clock.
 *
 * The resolved theme toggles the `.dark` / `.light` classes and `color-scheme`
 * on <html>. Telegram's host palette is disabled once a theme is resolved, so
 * the light/dark tokens in styles.css stay authoritative.
 */
export type ThemePreference = 'auto' | 'light' | 'dark'
export type ResolvedTheme = 'light' | 'dark'

// Versioned so values written by older builds are ignored: the legacy bundle
// used `vite-ui-theme` (light/dark/system) and an earlier release of this app
// used the unversioned `mirza.miniapp.theme`. Bumping the key lets the new
// defaults (auto) apply once, after which this app's own choices persist.
const THEME_STORAGE_KEY = 'mirza.miniapp.theme.v2'

/** Auto switches to dark at 21:00 and back to light at 07:00, local time. */
export const DARK_FROM_HOUR = 21
export const DARK_UNTIL_HOUR = 7
const RECHECK_INTERVAL_MS = 60_000

/** True between 21:00 and 07:00 local time (07:00 itself is already light). */
export function isNightTime(date: Date = new Date()): boolean {
  const hour = date.getHours()
  return hour >= DARK_FROM_HOUR || hour < DARK_UNTIL_HOUR
}

export function resolveTheme(
  preference: ThemePreference,
  date: Date = new Date(),
): ResolvedTheme {
  if (preference === 'light' || preference === 'dark') return preference
  return isNightTime(date) ? 'dark' : 'light'
}

function readStoredTheme(): ThemePreference {
  try {
    const stored = localStorage.getItem(THEME_STORAGE_KEY)
    if (stored === 'auto' || stored === 'light' || stored === 'dark') return stored
  } catch {
    // Storage unavailable: fall through to the auto default.
  }
  return 'auto'
}

export function applyTheme(
  preference: ThemePreference,
  date: Date = new Date(),
): ResolvedTheme {
  const resolved = resolveTheme(preference, date)
  const root = document.documentElement
  root.classList.toggle('dark', resolved === 'dark')
  root.classList.toggle('light', resolved === 'light')
  root.dataset.theme = preference
  root.dataset.themeResolved = resolved
  root.style.colorScheme = resolved

  // Telegram's inline palette is a pre-resolution fallback only; the resolved
  // light/dark tokens from styles.css must win from now on.
  applyTelegramThemeFallback(false)

  // Keep the host chrome (header, background, bottom bar) in step with the
  // resolved palette. No-op outside Telegram or on clients without the APIs.
  syncTelegramChrome()

  return resolved
}

/** Applies the stored preference before React renders (avoids a theme flash). */
export function applyStoredTheme(): ResolvedTheme {
  return applyTheme(readStoredTheme())
}

interface ThemeContextValue {
  theme: ThemePreference
  resolvedTheme: ResolvedTheme
  setTheme: (theme: ThemePreference) => void
}

const ThemeContext = createContext<ThemeContextValue | null>(null)

export function ThemeProvider({ children }: { children: ReactNode }) {
  const [theme, setThemeState] = useState<ThemePreference>(readStoredTheme)
  const [now, setNow] = useState(() => new Date())

  const resolvedTheme = resolveTheme(theme, now)

  useLayoutEffect(() => {
    applyTheme(theme, now)
  }, [theme, now])

  // In auto mode re-evaluate every minute and whenever the app becomes
  // visible/focused again, so the 21:00 flip happens without a reload.
  useEffect(() => {
    if (theme !== 'auto') return
    const recheck = () => setNow(new Date())
    const interval = window.setInterval(recheck, RECHECK_INTERVAL_MS)
    const onVisibilityChange = () => {
      if (document.visibilityState === 'visible') recheck()
    }
    document.addEventListener('visibilitychange', onVisibilityChange)
    window.addEventListener('focus', recheck)
    return () => {
      window.clearInterval(interval)
      document.removeEventListener('visibilitychange', onVisibilityChange)
      window.removeEventListener('focus', recheck)
    }
  }, [theme])

  const setTheme = useCallback((next: ThemePreference) => {
    setThemeState(next)
    setNow(new Date())
    try {
      localStorage.setItem(THEME_STORAGE_KEY, next)
    } catch {
      // Storage unavailable: the choice still applies for this session.
    }
  }, [])

  const value = useMemo<ThemeContextValue>(
    () => ({ theme, resolvedTheme, setTheme }),
    [theme, resolvedTheme, setTheme],
  )

  return <ThemeContext.Provider value={value}>{children}</ThemeContext.Provider>
}

export function useTheme(): ThemeContextValue {
  const context = useContext(ThemeContext)
  if (!context) throw new Error('useTheme must be used inside <ThemeProvider>')
  return context
}
