import type { Lang } from './i18n'

const FA_DIGITS = '۰۱۲۳۴۵۶۷۸۹'
const AR_DIGITS = '٠١٢٣٤٥٦٧٨٩'

/** Converts Persian/Arabic-Indic digits to ASCII so numeric inputs parse. */
export function toLatinDigits(value: string): string {
  return value.replace(/[۰-۹٠-٩]/g, (digit) => {
    const fa = FA_DIGITS.indexOf(digit)
    if (fa !== -1) return String(fa)
    return String(AR_DIGITS.indexOf(digit))
  })
}

/** Parses a user-typed Toman amount (Persian digits, separators) to an integer. */
export function parseAmount(value: string): number {
  const normalized = toLatinDigits(value).replace(/[^\d]/g, '')
  return normalized ? Number(normalized) : 0
}

/**
 * Strict integer parser for counts (GB, days) the API only accepts as ints.
 * Only ASCII or Persian digits are accepted; separators like "." "," "٫",
 * signs and letters are rejected instead of being stripped, so "1.5" can
 * never silently become 15. Returns null when invalid.
 */
export function parseIntegerInput(value: string): number | null {
  const trimmed = value.trim()
  if (!/^[0-9۰-۹]+$/.test(trimmed)) return null
  const numeric = Number(toLatinDigits(trimmed))
  return Number.isSafeInteger(numeric) ? numeric : null
}

export function formatNumber(value: number | string, lang: Lang): string {
  const numeric = typeof value === 'string' ? Number(value) : value
  if (!Number.isFinite(numeric)) return String(value)
  return new Intl.NumberFormat(lang === 'fa' ? 'fa-IR' : 'en-US', {
    maximumFractionDigits: 2,
  }).format(numeric)
}

/**
 * Integer Toman amount with grouping: Persian digits in fa, Latin in en.
 * Amounts are always whole Toman; fractions from the API are rounded.
 */
export function formatToman(value: number | string, lang: Lang): string {
  const numeric = typeof value === 'string' ? Number(value) : value
  if (!Number.isFinite(numeric)) return String(value)
  return new Intl.NumberFormat(lang === 'fa' ? 'fa-IR' : 'en-US', {
    maximumFractionDigits: 0,
  }).format(Math.round(numeric))
}

/**
 * Plain card digits, always Latin: Persian/Arabic-Indic digits are normalized
 * before everything non-numeric is dropped (`\D` alone would keep them).
 */
export function cardDigits(value: string | null | undefined): string {
  return toLatinDigits(value ?? '').replace(/\D/g, '')
}

/** Groups a card number in blocks of four, always with Latin digits (LTR). */
export function formatCardNumber(value: string | null | undefined): string {
  return cardDigits(value).replace(/(.{4})/g, '$1 ').trim()
}

export function formatTraffic(gb: number, lang: Lang): string {
  if (!Number.isFinite(gb)) return '—'
  const unit = lang === 'fa' ? 'گیگابایت' : 'GB'
  return `${formatNumber(gb, lang)} ${unit}`
}

/**
 * Localizes ASCII digits inside API-provided strings (dates, counts) for fa.
 * Never use this on usernames or URLs - those stay Latin and LTR.
 */
export function localizeDigits(value: string, lang: Lang): string {
  if (lang !== 'fa' || !value) return value
  return value.replace(/\d/g, (digit) => FA_DIGITS[Number(digit)] ?? digit)
}
