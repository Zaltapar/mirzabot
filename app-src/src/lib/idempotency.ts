import { newIdempotencyKey } from './buying'

/**
 * Idempotency keys for payment intents, kept in sessionStorage so closing and
 * reopening a sheet (or a WebView reload) retries the same intent instead of
 * creating a second order. The key is scoped and derived from the intent, so
 * editing the order produces a new one.
 */

const PREFIX = 'mirza.miniapp.idem.'
const ATTEMPT_PREFIX = 'mirza.miniapp.idem-attempt.'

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

function attemptStorageKey(scope: string, intent: string): string {
  return `${ATTEMPT_PREFIX}${scope}.${hashIntent(intent)}`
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

/**
 * The attempt index of one intent, persisted so a remount (or a reopened
 * sheet) replays the same idempotency key instead of falling back to the
 * first attempt. Defaults to 0.
 */
export function idempotencyAttempt(scope: string, intent: string): number {
  try {
    const raw = sessionStorage.getItem(attemptStorageKey(scope, intent))
    const value = Number(raw)
    return Number.isSafeInteger(value) && value >= 0 ? value : 0
  } catch {
    return 0
  }
}

/** Starts the next attempt of one intent and returns its index. */
export function nextIdempotencyAttempt(scope: string, intent: string): number {
  const next = idempotencyAttempt(scope, intent) + 1
  try {
    sessionStorage.setItem(attemptStorageKey(scope, intent), String(next))
  } catch {
    // Storage unavailable: the in-memory attempt still moves forward.
  }
  return next
}

/**
 * Forgets the stored key of exactly one intent (after it was delivered or
 * rejected). Other pending intents of the same scope keep their keys.
 */
export function clearIdempotencyKey(scope: string, intent: string): void {
  try {
    sessionStorage.removeItem(storageKey(scope, intent))
  } catch {
    // Ignore storage failures.
  }
}

/** Forgets every stored key of a scope. */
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
