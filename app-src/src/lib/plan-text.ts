import { formatNumber } from './format'
import type { Lang, TFunction } from './i18n'

/** "30 GB" / "نامحدود" labels shared by the plans list and checkout summary. */
export function trafficLabel(gb: number | string, t: TFunction, lang: Lang): string {
  const value = Number(gb)
  if (!Number.isFinite(value) || value <= 0) return t('plans.unlimitedTraffic')
  return `${formatNumber(value, lang)} ${t('plans.gb')}`
}

export function durationLabel(days: number | string, t: TFunction, lang: Lang): string {
  const value = Number(days)
  if (!Number.isFinite(value) || value <= 0) return t('plans.unlimitedTime')
  return `${formatNumber(value, lang)} ${t('plans.daysUnit')}`
}
