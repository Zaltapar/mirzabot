import { localizeDigits } from './format'
import type { Lang } from './i18n'
import { jalaliToGregorian } from './jalali'

/**
 * API date formatting.
 *
 * The PHP handlers mix calendars: `user_info.time_join` and support ticket
 * times are Jalali (`jdate`), while `Payment_report.time` is Gregorian
 * (`Y/m/d H:i:s`, Tehran). Persian shows Jalali with Persian digits, English
 * shows Gregorian with Latin digits.
 */

const DATE_TIME = /^(\d{4})\/(\d{1,2})\/(\d{1,2})(?:[ T](\d{1,2}:\d{2}(?::\d{2})?))?/

function pad(value: number): string {
  return String(value).padStart(2, '0')
}

function split(value: string | null | undefined): RegExpMatchArray | null {
  const text = (value ?? '').trim()
  return text ? text.match(DATE_TIME) : null
}

/** Formats an API Jalali date (join date, ticket time). */
export function formatJalaliDate(value: string | null | undefined, lang: Lang): string {
  const text = (value ?? '').trim()
  if (!text) return ''
  const match = split(text)
  if (!match) return localizeDigits(text, lang)
  const [, year, month, day, time] = match
  if (lang === 'fa') {
    return localizeDigits(`${year}/${pad(Number(month))}/${pad(Number(day))}${time ? ` ${time}` : ''}`, lang)
  }
  const gregorian = jalaliToGregorian(Number(year), Number(month), Number(day))
  if (!gregorian) return text
  return `${gregorian.gy}/${pad(gregorian.gm)}/${pad(gregorian.gd)}${time ? ` ${time}` : ''}`
}

/** Formats an API Gregorian date (payment history time). */
export function formatGregorianDate(value: string | null | undefined, lang: Lang): string {
  const text = (value ?? '').trim()
  if (!text) return ''
  const match = split(text)
  if (!match) return localizeDigits(text, lang)
  const [, year, month, day, time] = match
  if (lang !== 'fa') {
    return `${year}/${pad(Number(month))}/${pad(Number(day))}${time ? ` ${time}` : ''}`
  }
  try {
    const date = new Date(Number(year), Number(month) - 1, Number(day))
    const formatted = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).format(date)
    return `${formatted}${time ? ` ${localizeDigits(time, lang)}` : ''}`
  } catch {
    return localizeDigits(text, lang)
  }
}
