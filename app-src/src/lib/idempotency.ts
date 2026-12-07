import { newIdempotencyKey } from './buying'

/**
 * Idempotency keys for payment intents, kept in sessionStorage so closing and
 * reopening a sheet (or a WebView reload) retries the same intent instead of
 * creating a second order. The key is scoped and derived from the intent, so
 * editing the order produces a new one.
 */

const PREFIX = 'mirza.miniapp.idem.'

/** Small deterministic hash; only used to bucket intents, not for security. */
function hashIntent(value: string): string {
  let hash = 5381
  for (let index = 0; index < value.length; index += 1) {
    hash = ((hash << 5) + hash + value.charCodeAt(index)) >>> 0
  }
  return hash.toString(36)
}

function storageKey(scope: string, intent: string): string {
  return `${PREFIX}${scope}.${hashIntent(intent)}`
}

/** Returns the stored key for this intent, creating it on first use. */
export function persistentIdempotencyKey(scope: string, intent: string): string {
  const key = storageKey(scope, intent)
  try {
    const existing = sessionStorage.getItem(key)
    if (existing) return existing
    const created = newIdempotencyKey()
    sessionStorage.setItem(key, created)
    return created
  } catch {
    // Storage unavailable: a per-call key still prevents a double tap, but a
    // retry after remount cannot replay.
    return newIdempotencyKey()
  }
}

/** Forgets every stored key of a scope (after a confirmed success). */
export function clearIdempotencyKeys(scope: string): void {
  const prefix = `${PREFIX}${scope}.`
  try {
    const keys: string[] = []
    for (let index = 0; index < sessionStorage.length; index += 1) {
      const key = sessionStorage.key(index)
      if (key?.startsWith(prefix)) keys.push(key)
    }
    keys.forEach((key) => sessionStorage.removeItem(key))
  } catch {
    // Ignore storage failures.
  }
}
