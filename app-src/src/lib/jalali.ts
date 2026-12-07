/**
 * Jalali (Solar Hijri) calendar helpers.
 *
 * api/miniapp.php formats expiry dates with jdate('Y/m/d') in the Jalali
 * calendar, so "days left" needs a Jalali -> Gregorian conversion. This is the
 * small jalaali-js algorithm (MIT), kept dependency-free.
 */

function div(a: number, b: number): number {
  return Math.trunc(a / b)
}

function mod(a: number, b: number): number {
  return a - Math.floor(a / b) * b
}

const BREAKS = [
  -61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394,
  2456, 3178,
]

function jalCal(jy: number): { gy: number; march: number } {
  const bl = BREAKS.length
  const gy = jy + 621
  let leapJ = -14
  let jp = BREAKS[0]
  let jump = 0

  for (let i = 1; i < bl; i += 1) {
    const jm = BREAKS[i]
    jump = jm - jp
    if (jy < jm) break
    leapJ = leapJ + div(jump, 33) * 8 + div(mod(jump, 33), 4)
    jp = jm
  }
  const n = jy - jp
  leapJ = leapJ + div(n, 33) * 8 + div(mod(n, 33) + 3, 4)
  if (mod(jump, 33) === 4 && jump - n === 4) leapJ += 1

  const leapG = div(gy, 4) - div((div(gy, 100) + 1) * 3, 4) - 150
  const march = 20 + leapJ - leapG
  return { gy, march }
}

/** Julian day number for a Gregorian calendar date. */
function g2d(gy: number, gm: number, gd: number): number {
  let d =
    div((gy + div(gm - 8, 6) + 100100) * 1461, 4) +
    div(153 * mod(gm + 9, 12) + 2, 5) +
    gd -
    34840408
  d = d - div(div(gy + 100100 + div(gm - 8, 6), 100) * 3, 4) + 752
  return d
}

function d2g(jdn: number): { gy: number; gm: number; gd: number } {
  const j = 4 * jdn + 139361631
  const jd = j + div(div(4 * jdn + 183187720, 146097) * 3, 4) * 4 - 3908
  const i = div(mod(jd, 1461), 4) * 5 + 308
  const gd = div(mod(i, 153), 5) + 1
  const gm = mod(div(i, 153), 12) + 1
  const gy = div(jd, 1461) - 100100 + div(8 - gm, 6)
  return { gy, gm, gd }
}

/** Converts a Jalali date to Gregorian. Returns null for out-of-range input. */
export function jalaliToGregorian(
  jy: number,
  jm: number,
  jd: number,
): { gy: number; gm: number; gd: number } | null {
  if (!Number.isFinite(jy) || !Number.isFinite(jm) || !Number.isFinite(jd)) return null
  if (jy < 1 || jm < 1 || jm > 12 || jd < 1 || jd > 31) return null
  const { gy, march } = jalCal(jy)
  const jdn = g2d(gy, 3, march) + (jm - 1) * 31 - div(jm, 7) * (jm - 7) + jd - 1
  return d2g(jdn)
}

/** Today's Gregorian calendar date in Tehran (the panel's timezone). */
function todayInTehran(now: Date): { y: number; m: number; d: number } {
  try {
    const parts = new Intl.DateTimeFormat('en-US', {
      timeZone: 'Asia/Tehran',
      year: 'numeric',
      month: 'numeric',
      day: 'numeric',
    }).formatToParts(now)
    const read = (type: string) => Number(parts.find((part) => part.type === type)?.value ?? 0)
    const y = read('year')
    const m = read('month')
    const d = read('day')
    if (y > 0 && m > 0 && d > 0) return { y, m, d }
  } catch {
    // Intl time zones are unavailable on very old WebViews.
  }
  return { y: now.getFullYear(), m: now.getMonth() + 1, d: now.getDate() }
}

const JALALI_PATTERN = /(\d{4})\/(\d{1,2})\/(\d{1,2})/

export interface DaysLeft {
  /** Whole days until expiry; negative when already expired. */
  days: number
  /** True when the API reported an unlimited service. */
  unlimited: boolean
}

/**
 * Parses the panel's Jalali expiry string ("1403/09/15") and returns days left.
 * Unlimited services ("unlimited" / "نامحدود") return unlimited: true.
 * Anything unparseable returns null so callers can show a neutral value.
 */
export function daysLeftFromExpire(
  expire: string | null | undefined,
  now = new Date(),
): DaysLeft | null {
  if (!expire) return null
  const value = expire.trim()
  if (!value) return null
  if (/unlimited|نامحدود/i.test(value)) return { days: 0, unlimited: true }
  const match = value.match(JALALI_PATTERN)
  if (!match) return null
  const target = jalaliToGregorian(Number(match[1]), Number(match[2]), Number(match[3]))
  if (!target) return null
  const today = todayInTehran(now)
  const targetUtc = Date.UTC(target.gy, target.gm - 1, target.gd)
  const todayUtc = Date.UTC(today.y, today.m - 1, today.d)
  return { days: Math.round((targetUtc - todayUtc) / 86_400_000), unlimited: false }
}
