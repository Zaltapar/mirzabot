/**
 * React Router basename: the mini app shell lives at /app/index.php, while in
 * the Vite dev server it is served from the root. Supports subdirectory
 * deployments such as /mirza/app/ as well.
 */
export function getAppBasename(): string {
  if (import.meta.env.DEV) return '/'
  const match = window.location.pathname.match(/^(.*?\/app)(?:\/|$)/)
  return match?.[1] ?? '/'
}
