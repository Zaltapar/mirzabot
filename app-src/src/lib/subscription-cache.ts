/**
 * Last-known subscription link per service, kept in localStorage so the QR
 * code and copy action still work when the API is unreachable (offline, panel
 * outage). Only public subscription URLs are stored - never credentials.
 */

export interface CachedSubscription {
  link: string
  savedAt: number
}

const PREFIX = 'mirza.miniapp.sub.'
const MAX_LINK_LENGTH = 2048

function storageKey(username: string): string {
  return `${PREFIX}${username.trim().toLowerCase()}`
}

function isUsableLink(value: unknown): value is string {
  return (
    typeof value === 'string' &&
    value.length > 0 &&
    value.length <= MAX_LINK_LENGTH &&
    /^https?:\/\//i.test(value)
  )
}

export function readCachedSubscription(username: string): CachedSubscription | null {
  if (!username) return null
  try {
    const raw = localStorage.getItem(storageKey(username))
    if (!raw) return null
    const parsed = JSON.parse(raw) as Partial<CachedSubscription>
    if (!isUsableLink(parsed.link)) return null
    return {
      link: parsed.link,
      savedAt: typeof parsed.savedAt === 'number' ? parsed.savedAt : 0,
    }
  } catch {
    return null
  }
}

export function writeCachedSubscription(username: string, link: string): void {
  if (!username || !isUsableLink(link)) return
  try {
    const value: CachedSubscription = { link, savedAt: Date.now() }
    localStorage.setItem(storageKey(username), JSON.stringify(value))
  } catch {
    // Storage can be unavailable (private mode); the live data still works.
  }
}

export function clearCachedSubscription(username: string): void {
  if (!username) return
  try {
    localStorage.removeItem(storageKey(username))
  } catch {
    // Ignore storage failures.
  }
}

/** Drops every cached subscription link (logout / Telegram identity change). */
export function clearAllCachedSubscriptions(): void {
  try {
    const keys: string[] = []
    for (let index = 0; index < localStorage.length; index += 1) {
      const key = localStorage.key(index)
      if (key?.startsWith(PREFIX)) keys.push(key)
    }
    keys.forEach((key) => localStorage.removeItem(key))
  } catch {
    // Ignore storage failures.
  }
}
