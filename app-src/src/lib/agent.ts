import { ApiError, action } from './api'
import { formatJalaliDate, formatUnixDate } from './dates'
import { apiErrorMessage } from './error-message'
import { toLatinDigits } from './format'
import type { Lang, TranslationKey } from './i18n'
import type { AgentPrices } from './types'

/**
 * Representative console helpers.
 *
 * The naming rule mirrors api/miniapp.php (and the bot's selectname flow):
 * `~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i` - 3 to 33 Latin characters, starting
 * with a letter, never starting or ending with an underscore.
 */
export const AGENT_NAME_PATTERN = /^(?!_)[a-z][a-z\d_]{2,32}(?<!_)$/i

export function normalizeAgentName(value: string): string {
  return value.trim()
}

/** True for a prefix the server will accept ('none' is the unset default). */
export function isValidAgentName(value: string): boolean {
  const name = normalizeAgentName(value)
  if (!name || name.toLowerCase() === 'none') return false
  return AGENT_NAME_PATTERN.test(name)
}

/** Non-negative integer from a price field, or null when it is not one. */
export function parsePriceInput(value: string): number | null {
  const raw = toLatinDigits(value).trim()
  if (!raw || !/^\d+$/.test(raw)) return null
  const numeric = Number(raw)
  return Number.isSafeInteger(numeric) ? numeric : null
}

/**
 * A sale timestamp: invoice.time_sell is either a numeric Unix timestamp or a
 * legacy Jalali datetime string, so both formats are handled.
 */
export function formatAgentTime(value: string | number | null | undefined, lang: Lang): string {
  const raw = String(value ?? '').trim()
  if (!raw || /^0+$/.test(raw)) return ''
  if (/^\d+$/.test(raw)) return formatUnixDate(raw, lang)
  return formatJalaliDate(raw, lang)
}

/** Dictionary key for a sale-limit period code. */
export function agentPeriodKey(period: string | null | undefined): TranslationKey {
  switch (String(period ?? '').trim().toLowerCase()) {
    case 'daily':
      return 'agent.periodDaily'
    case 'monthly':
      return 'agent.periodMonthly'
    default:
      return 'agent.periodNone'
  }
}

export async function saveAgentNaming(name: string): Promise<{ name: string }> {
  const response = await action<{ name: string }>(
    'agent_naming_set',
    { name: normalizeAgentName(name) },
    { method: 'POST' },
  )
  return response.obj
}

export async function saveAgentPrices(prices: AgentPrices): Promise<AgentPrices> {
  const response = await action<AgentPrices>(
    'agent_prices_set',
    {
      pricevolume: prices.pricevolume,
      pricetime: prices.pricetime,
      minpricevolume: prices.minpricevolume,
      minpricetime: prices.minpricetime,
    },
    { method: 'POST' },
  )
  return response.obj
}

const AGENT_ERROR_KEYS: Record<string, TranslationKey> = {
  not_agent: 'agent.errorNotAgent',
  name_required: 'agent.errorNameRequired',
  name_reserved: 'agent.errorNameReserved',
  name_invalid: 'agent.errorNameInvalid',
  price_invalid: 'agent.errorPriceInvalid',
  price_required: 'agent.errorPriceRequired',
  price_below_min: 'agent.errorPriceBelowMin',
  botsaz_not_found: 'agent.errorBotMissing',
}

/** Maps the agent_* business error codes to dictionary text. */
export function agentErrorMessage(
  error: unknown,
  t: (key: TranslationKey) => string,
): string {
  if (error instanceof ApiError) {
    const key = AGENT_ERROR_KEYS[error.message]
    if (key) return t(key)
  }
  return apiErrorMessage(error, t)
}
