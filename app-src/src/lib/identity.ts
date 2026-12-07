import { clearToken, clearTokenOwner, tokenOwnerMismatch } from './api'
import { clearBotLink } from './bot-link'
import { clearAllCachedSubscriptions } from './subscription-cache'

/**
 * Everything stored on the device for one Telegram account. Logging out or
 * detecting a different Telegram user must drop all of it, otherwise the next
 * account sees the previous one's token, subscription links or bot link.
 */
export function clearIdentityStorage(): void {
  clearToken()
  clearTokenOwner()
  clearAllCachedSubscriptions()
  clearBotLink()
}

/**
 * Compares the stored token owner with the running Telegram user and wipes the
 * stored identity on mismatch. Returns true when something was cleared.
 */
export function reconcileIdentity(): boolean {
  if (!tokenOwnerMismatch()) return false
  clearIdentityStorage()
  return true
}
