export {}

/**
 * Minimal subset of the Telegram WebApp API that this app uses as a fallback
 * when the @tma.js SDK is unavailable (old clients, plain browser). The script
 * app/index.php loads (js/telegram-web-app.js) provides the full implementation.
 */
interface TelegramThemeParams {
  bg_color?: string
  text_color?: string
  hint_color?: string
  link_color?: string
  button_color?: string
  button_text_color?: string
  secondary_bg_color?: string
  header_bg_color?: string
  accent_text_color?: string
  section_bg_color?: string
  section_header_text_color?: string
  section_separator_color?: string
  subtitle_text_color?: string
  destructive_text_color?: string
}

interface TelegramInsets {
  top: number
  right: number
  bottom: number
  left: number
}

interface TelegramBackButton {
  isVisible: boolean
  show(): void
  hide(): void
  onClick(callback: () => void): void
  offClick(callback: () => void): void
}

interface TelegramMainButton {
  text: string
  isVisible: boolean
  isActive: boolean
  isProgressVisible: boolean
  setText(text: string): void
  setParams?(params: { color?: string; text_color?: string }): void
  show(): void
  hide(): void
  enable(): void
  disable(): void
  showProgress(leaveActive?: boolean): void
  hideProgress(): void
  onClick(callback: () => void): void
  offClick(callback: () => void): void
}

interface TelegramHapticFeedback {
  impactOccurred(style: 'light' | 'medium' | 'heavy' | 'rigid' | 'soft'): void
  notificationOccurred(type: 'error' | 'success' | 'warning'): void
  selectionChanged(): void
}

interface TelegramWebApp {
  initData: string
  initDataUnsafe: {
    user?: {
      id: number
      first_name?: string
      last_name?: string
      username?: string
      language_code?: string
      photo_url?: string
    }
    start_param?: string
  }
  themeParams: TelegramThemeParams
  colorScheme: 'light' | 'dark'
  platform: string
  version: string
  viewportHeight: number
  viewportStableHeight: number
  isExpanded: boolean
  safeAreaInset?: TelegramInsets
  contentSafeAreaInset?: TelegramInsets
  ready(): void
  expand(): void
  close(): void
  openLink?(url: string): void
  openTelegramLink?(url: string): void
  onEvent(event: string, callback: () => void): void
  offEvent(event: string, callback: () => void): void
  disableVerticalSwipes?(): void
  enableVerticalSwipes?(): void
  BackButton: TelegramBackButton
  MainButton: TelegramMainButton
  HapticFeedback: TelegramHapticFeedback
}

declare global {
  interface Window {
    Telegram?: { WebApp?: TelegramWebApp }
  }
}
