import type { Lang } from './i18n'

export function formatNumber(value: number | string, lang: Lang): string {
  const numeric = typeof value === 'string' ? Number(value) : value
  if (!Number.isFinite(numeric)) return String(value)
  return new Intl.NumberFormat(lang === 'fa' ? 'fa-IR' : 'en-US', {
    maximumFractionDigits: 2,
  }).format(numeric)
}

export function formatTraffic(gb: number, lang: Lang): string {
  if (!Number.isFinite(gb)) return '—'
  const unit = lang === 'fa' ? 'گیگابایت' : 'GB'
  return `${formatNumber(gb, lang)} ${unit}`
}
