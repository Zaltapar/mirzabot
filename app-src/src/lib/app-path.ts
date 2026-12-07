/**
 * Mini app path helpers. The mini app shell lives at /app/index.php (or a
 * subdirectory deployment such as /mirza/app/), while the Vite dev server
 * serves it from the root.
 */

/** The pathname without a trailing /index.php, so it behaves like the directory. */
export function normalizeAppPath(pathname: string): string {
  return pathname.replace(/\/index\.php$/i, '/')
}

/**
 * Rewrites /app/index.php to /app/ before the router mounts, so a direct hit on
 * the shell file resolves exactly like the directory URL (and deep links keep
 * working). Runs once at startup.
 */
export function normalizeAppLocation(): void {
  if (!/\/index\.php$/i.test(window.location.pathname)) return
  const url = new URL(window.location.href)
  url.pathname = normalizeAppPath(url.pathname)
  window.history.replaceState(window.history.state, '', url)
}

function currentPathname(): string {
  return normalizeAppPath(window.location.pathname)
}

/** React Router basename: /app, /mirza/app, or / when not under an app dir. */
export function getAppBasename(): string {
  if (import.meta.env.DEV) return '/'
  const match = currentPathname().match(/^(.*?\/app)(?:\/|$)/)
  return match?.[1] ?? '/'
}

/**
 * API root for the PHP endpoints. The app may be deployed in a subdirectory,
 * so the API lives next to the app directory: /app -> /api,
 * /mirza/app -> /mirza/api. Falls back to the same origin when the app is not
 * mounted under an /app segment.
 */
export function getApiBase(
  pathname: string = currentPathname(),
  origin: string = window.location.origin,
): string {
  const match = pathname.match(/^(.*?)\/app(?:\/|$)/)
  const prefix = match?.[1] ?? ''
  return `${origin}${prefix}/api`
}
