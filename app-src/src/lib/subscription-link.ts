/**
 * Subscription links come from the panel (or the offline cache), so they are
 * untrusted input. Only absolute http(s) URLs may be rendered, copied or
 * opened; anything else (javascript:, data:, file:, relative paths, garbage)
 * is treated as "no link".
 */
export function safeSubscriptionLink(value: string): string {
  if (typeof value !== 'string') return ''
  const link = value.trim()
  if (!link) return ''
  try {
    const parsed = new URL(link)
    return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? link : ''
  } catch {
    return ''
  }
}
