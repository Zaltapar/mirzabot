/**
 * One-tap import links for popular VPN clients. The subscription URL is the
 * only thing passed along; each scheme is the client's documented handler.
 * They are best-effort: a browser without the app installed simply ignores
 * them, so the copy/QR options stay visible next to these buttons.
 */

export interface ImportClient {
  id: 'v2rayng' | 'streisand' | 'hiddify' | 'singbox' | 'happ'
  /** Client brand name (proper noun, not translated). */
  label: string
  build: (subscriptionUrl: string) => string
}

const NAME = 'ZaltiVPN'

export const IMPORT_CLIENTS: ImportClient[] = [
  {
    id: 'v2rayng',
    label: 'v2rayNG',
    build: (url) => `v2rayng://install-sub?url=${encodeURIComponent(url)}&name=${encodeURIComponent(NAME)}`,
  },
  {
    id: 'streisand',
    label: 'Streisand',
    build: (url) => `streisand://import/${encodeURIComponent(url)}`,
  },
  {
    id: 'hiddify',
    label: 'Hiddify',
    build: (url) => `hiddify://import/${url}#${encodeURIComponent(NAME)}`,
  },
  {
    id: 'singbox',
    label: 'sing-box',
    build: (url) => `sing-box://import-remote-profile?url=${encodeURIComponent(url)}#${encodeURIComponent(NAME)}`,
  },
  {
    id: 'happ',
    label: 'Happ',
    // Happ imports a subscription from the tail of happ://add/<url>; its parser
    // percent-decodes the tail, so the subscription URL is encoded here.
    // https://docs.happ.info/main/faq/adding-configuration-subscription
    build: (url) => `happ://add/${encodeURIComponent(url)}`,
  },
]
