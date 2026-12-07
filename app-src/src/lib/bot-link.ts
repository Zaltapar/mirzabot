/**
 * The mini app API never exposes the bot username, but the card-to-card
 * top-up result contains the receipt deep link (`https://t.me/<bot>`). Cache
 * it so the support chat and the referral share can reuse the real bot link
 * once it is known.
 */

const BOT_LINK_KEY = 'mirza.miniapp.botlink'
const TELEGRAM_LINK = /^https?:\/\/(?:t|telegram)\.me\/([A-Za-z0-9_]{4,32})\/?$/i

export function rememberBotLink(url: string | null | undefined): void {
  const match = (url ?? '').trim().match(TELEGRAM_LINK)
  if (!match) return
  try {
    localStorage.setItem(BOT_LINK_KEY, `https://t.me/${match[1]}`)
  } catch {
    // Storage unavailable: the link simply stays unknown for this session.
  }
}

/** `https://t.me/<bot>` when known, otherwise an empty string. */
export function getBotLink(): string {
  try {
    return localStorage.getItem(BOT_LINK_KEY) ?? ''
  } catch {
    return ''
  }
}

/** Forgets the cached bot link (logout / Telegram identity change). */
export function clearBotLink(): void {
  try {
    localStorage.removeItem(BOT_LINK_KEY)
  } catch {
    // Ignore storage failures.
  }
}
