import { action } from './api'

/** Account-level actions from api/miniapp.php (terms, logout, reports). */

export async function acceptTerms(): Promise<void> {
  await action<{ accepted: boolean }>('terms_accept', {}, { method: 'POST' })
}

/** Revokes the current bearer token server-side; the caller closes the WebView. */
export async function logoutSession(): Promise<void> {
  await action('logout', {}, { method: 'POST' })
}

export async function reportIssue(
  text: string,
  username?: string,
): Promise<{ ticket: string }> {
  const params: Record<string, string> = { text }
  if (username) params.username = username
  return (await action<{ ticket: string }>('report_issue', params, { method: 'POST' })).obj
}
