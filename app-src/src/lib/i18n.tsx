import {
  createContext,
  useCallback,
  useContext,
  useLayoutEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react'

export type Lang = 'fa' | 'en'
export type Dir = 'rtl' | 'ltr'

const LANG_STORAGE_KEY = 'mirza.miniapp.lang'

const fa = {
  'app.name': 'میرزا',
  'app.tagline': 'سرویس VPN شما، در تلگرام',

  'nav.home': 'خانه',
  'nav.plans': 'پلن‌ها',
  'nav.account': 'حساب',

  'common.loading': 'در حال بارگذاری…',
  'common.retry': 'تلاش دوباره',
  'common.cancel': 'انصراف',
  'common.save': 'ذخیره',
  'common.copy': 'کپی',
  'common.copied': 'کپی شد',
  'common.balance': 'موجودی',
  'common.toman': 'تومان',
  'common.unknown': 'نامشخص',
  'common.comingSoon': 'به‌زودی',
  'common.comingSoonDesc': 'این بخش در فاز بعدی تکمیل می‌شود.',
  'common.back': 'بازگشت',
  'common.search': 'جستجو',
  'common.notFound': 'صفحه پیدا نشد',
  'common.notFoundDesc': 'آدرس واردشده وجود ندارد یا حذف شده است.',
  'common.goHome': 'بازگشت به خانه',
  'common.language': 'زبان',
  'common.prev': 'قبلی',
  'common.next': 'بعدی',
  'common.pageOf': 'صفحه {page} از {total}',
  'common.empty': 'موردی وجود ندارد',
  'common.seeAll': 'مشاهده همه',
  'common.close': 'بستن',
  'common.done': 'تمام',
  'common.change': 'تغییر',

  'home.title': 'خانه',
  'home.greeting': 'سلام',
  'home.subtitle': 'خلاصه‌ای از حساب و سرویس‌های شما',
  'home.balance': 'موجودی کیف پول',
  'home.balanceHint': 'برای خرید یا تمدید از موجودی کیف پول استفاده می‌شود',
  'home.quickPlans': 'خرید پلن',
  'home.quickServices': 'سرویس‌های من',
  'home.quickWallet': 'کیف پول',
  'home.quickSupport': 'پشتیبانی',
  'home.servicesTitle': 'سرویس‌های فعال',
  'home.servicesEmpty': 'هنوز سرویس فعالی ندارید',

  'plans.title': 'پلن‌ها',
  'plans.subtitle': 'کشور، دسته‌بندی و حجم مورد نظر را انتخاب کنید',
  'plans.chooseCountry': 'کشور را انتخاب کنید',
  'plans.chooseCountryDesc': 'پنل مورد نظر خود را برای مشاهده پلن‌ها انتخاب کنید.',
  'plans.noCountries': 'کشوری برای خرید موجود نیست',
  'plans.noCountriesDesc': 'در حال حاضر پنلی برای فروش فعال نیست. بعداً دوباره تلاش کنید.',
  'plans.change': 'تغییر',
  'plans.category': 'دسته‌بندی',
  'plans.duration': 'مدت زمان',
  'plans.all': 'همه',
  'plans.products': 'پلن‌ها',
  'plans.noProducts': 'پلنی پیدا نشد',
  'plans.noProductsDesc': 'برای این انتخاب پلنی موجود نیست. فیلترها را تغییر دهید یا بعداً دوباره سر بزنید.',
  'plans.clearFilters': 'حذف فیلترها',
  'plans.gb': 'گیگابایت',
  'plans.daysUnit': 'روز',
  'plans.unlimitedTraffic': 'حجم نامحدود',
  'plans.unlimitedTime': 'زمان نامحدود',
  'plans.traffic': 'حجم',
  'plans.custom': 'حجم دلخواه',
  'plans.customDesc': 'حجم و مدت سرویس را خودتان انتخاب کنید',
  'plans.trafficGb': 'حجم (گیگابایت)',
  'plans.days': 'مدت (روز)',
  'plans.trafficRange': 'از {min} تا {max} گیگابایت',
  'plans.trafficMinOnly': 'حداقل {min} گیگابایت',
  'plans.timeRange': 'از {min} تا {max} روز',
  'plans.timeMinOnly': 'حداقل {min} روز',
  'plans.priceEstimate': 'مبلغ محاسبه‌شده',
  'plans.customUnavailable': 'خرید حجم دلخواه برای این کشور فعال نیست.',
  'plans.continue': 'ادامه خرید',
  'plans.pricesNote': 'همه قیمت‌ها به {unit} است.',

  'checkout.title': 'تکمیل خرید',
  'checkout.plan': 'پلن',
  'checkout.country': 'کشور',
  'checkout.price': 'مبلغ',
  'checkout.username': 'نام کاربری دلخواه',
  'checkout.usernamePlaceholder': 'مثلاً mirza_user',
  'checkout.usernameHint': 'اختیاری؛ ۳ تا ۳۳ کاراکتر لاتین که با حرف شروع شود.',
  'checkout.usernameInvalid': 'نام کاربری نامعتبر است؛ فقط حروف لاتین، عدد و زیرخط، بدون زیرخط در پایان.',
  'checkout.note': 'یادداشت',
  'checkout.notePlaceholder': 'یادداشت اختیاری برای این سرویس',
  'checkout.balance': 'موجودی کیف پول',
  'checkout.shortfall': 'کسری موجودی',
  'checkout.pay': 'پرداخت از کیف پول',
  'checkout.topUp': 'شارژ کیف پول',
  'checkout.processing': 'در حال پرداخت…',
  'checkout.successTitle': 'خرید موفق',
  'checkout.successDesc': 'سرویس شما ساخته شد. از بخش سرویس‌های من می‌توانید آن را مدیریت کنید.',
  'checkout.orderId': 'شماره سفارش',
  'checkout.viewService': 'مشاهده سرویس',
  'checkout.termsRequired': 'برای خرید ابتدا قوانین را در ربات تأیید کنید.',
  'checkout.channelRequired': 'برای خرید ابتدا در کانال‌های اعلام‌شده عضو شوید.',
  'checkout.featureDisabled': 'خرید از مینی‌اپ در حال حاضر غیرفعال است.',

  'topup.title': 'شارژ کیف پول',
  'topup.amount': 'مبلغ شارژ (تومان)',
  'topup.minAmount': 'حداقل مبلغ شارژ: {amount} تومان',
  'topup.method': 'روش پرداخت',
  'topup.methodCard': 'کارت‌به‌کارت',
  'topup.methodCardDesc': 'واریز به کارت و ارسال رسید در ربات',
  'topup.methodZarinpal': 'زرین‌پال',
  'topup.methodZarinpalDesc': 'پرداخت آنلاین با درگاه زرین‌پال',
  'topup.methodAqayepardakht': 'آقای پرداخت',
  'topup.methodAqayepardakhtDesc': 'پرداخت آنلاین با درگاه آقای پرداخت',
  'topup.methodVariza': 'وریزا',
  'topup.methodVarizaDesc': 'پرداخت آنلاین با درگاه وریزا',
  'topup.submit': 'ادامه پرداخت',
  'topup.disabledMethod': 'این روش پرداخت در حال حاضر فعال نیست.',
  'topup.invalidAmount': 'مبلغ واردشده معتبر نیست.',
  'topup.cardUnavailable': 'پرداخت کارت‌به‌کارت در حال حاضر امکان‌پذیر نیست.',
  'topup.gatewayUnavailable': 'ساخت لینک پرداخت ممکن نشد. روش دیگری را امتحان کنید.',
  'topup.cardInstructions': 'مبلغ {amount} تومان را به کارت زیر واریز کنید، سپس رسید را در چت ربات ارسال کنید.',
  'topup.cardNumber': 'شماره کارت',
  'topup.cardName': 'به نام',
  'topup.sendReceipt': 'ارسال رسید در ربات',
  'topup.gatewayInstructions': 'پرداخت را در صفحه درگاه کامل کنید، سپس به مینی‌اپ برگردید.',
  'topup.openGateway': 'باز کردن درگاه پرداخت',
  'topup.waiting': 'در انتظار پرداخت',
  'topup.waitingDesc': 'پس از پرداخت، وضعیت به‌صورت خودکار بررسی می‌شود.',
  'topup.checkNow': 'بررسی وضعیت',
  'topup.checking': 'در حال بررسی…',
  'topup.notConfirmed': 'پرداخت هنوز تأیید نشده است. اگر پرداخت کرده‌اید کمی بعد دوباره بررسی کنید.',
  'topup.confirmed': 'شارژ انجام شد',
  'topup.confirmedDesc': 'موجودی کیف پول شما به‌روز شد.',
  'topup.newPayment': 'پرداخت جدید',

  'services.title': 'سرویس‌های من',
  'services.subtitle': 'سرویس‌های فعال و منقضی‌شده شما',
  'services.searchPlaceholder': 'جستجوی نام کاربری…',
  'services.empty': 'سرویسی پیدا نشد',
  'services.emptyDesc': 'هنوز خریدی انجام نداده‌اید یا سرویسی با این نام وجود ندارد.',
  'services.count': '{count} سرویس',

  'service.title': 'جزئیات سرویس',
  'service.notFound': 'سرویس پیدا نشد',
  'service.notFoundDesc': 'این سرویس حذف شده یا متعلق به حساب شما نیست.',
  'service.traffic': 'ترافیک',
  'service.total': 'کل',
  'service.used': 'مصرف‌شده',
  'service.remaining': 'باقی‌مانده',
  'service.expire': 'تاریخ انقضا',
  'service.status': 'وضعیت',
  'service.lastUpdate': 'آخرین به‌روزرسانی',
  'service.online': 'آخرین اتصال',
  'service.configs': 'کانفیگ‌ها',
  'service.noConfigs': 'کانفیگی برای نمایش وجود ندارد',
  'service.qr': 'کد QR اشتراک',

  'wallet.title': 'کیف پول',
  'wallet.subtitle': 'موجودی و پرداخت‌های شما',
  'wallet.empty': 'تاریخچه پرداخت خالی است',
  'wallet.emptyDesc': 'پس از اولین شارژ یا خرید، تراکنش‌ها اینجا نمایش داده می‌شوند.',
  'wallet.history': 'تاریخچه پرداخت',

  'account.title': 'حساب من',
  'account.subtitle': 'اطلاعات حساب و تنظیمات',
  'account.invite': 'کد دعوت',
  'account.phone': 'شماره تماس',
  'account.memberSince': 'تاریخ عضویت',
  'account.orders': 'سفارش‌ها',
  'account.payments': 'پرداخت‌ها',
  'account.group': 'نوع حساب',
  'account.language': 'زبان برنامه',
  'account.about': 'درباره',
  'account.aboutDesc': 'مینی‌اپ رسمی میرزا برای مدیریت سرویس و خرید در تلگرام.',
  'account.version': 'نسخه',

  'support.title': 'پشتیبانی',
  'support.subtitle': 'تیکت و راهنمای سرویس',
  'support.empty': 'پشتیبانی در فاز بعدی',
  'support.emptyDesc': 'ثبت تیکت و مشاهده پاسخ‌ها به‌زودی به این صفحه اضافه می‌شود.',

  'auth.checking': 'در حال بررسی حساب…',
  'auth.openInTelegram': 'برنامه را داخل تلگرام باز کنید',
  'auth.openInTelegramDesc': 'برای ورود خودکار، مینی‌اپ باید از داخل تلگرام اجرا شود.',
  'auth.failed': 'ورود ناموفق بود',
  'auth.retry': 'تلاش دوباره برای ورود',

  'errors.title': 'خطا',
  'errors.network': 'اتصال به سرور برقرار نشد.',
  'errors.blocked': 'حساب شما مسدود شده است. با پشتیبانی تماس بگیرید.',
  'errors.rateLimited': 'درخواست‌های بیش از حد. کمی بعد دوباره تلاش کنید.',
  'errors.unauthorized': 'نشست شما منقضی شده است. دوباره وارد شوید.',
  'errors.server': 'خطای سرور. دوباره تلاش کنید.',
  'errors.unknown': 'خطای نامشخصی رخ داد.',

  'status.active': 'فعال',
  'status.disabled': 'غیرفعال',
  'status.expired': 'منقضی',
  'status.limited': 'اتمام حجم',
  'status.onHold': 'در انتظار',
  'status.unknown': 'نامشخص',
} as const

export type TranslationKey = keyof typeof fa

const en: Record<TranslationKey, string> = {
  'app.name': 'Mirza',
  'app.tagline': 'Your VPN service, inside Telegram',

  'nav.home': 'Home',
  'nav.plans': 'Plans',
  'nav.account': 'Account',

  'common.loading': 'Loading…',
  'common.retry': 'Try again',
  'common.cancel': 'Cancel',
  'common.save': 'Save',
  'common.copy': 'Copy',
  'common.copied': 'Copied',
  'common.balance': 'Balance',
  'common.toman': 'Toman',
  'common.unknown': 'Unknown',
  'common.comingSoon': 'Coming soon',
  'common.comingSoonDesc': 'This section is completed in the next phase.',
  'common.back': 'Back',
  'common.search': 'Search',
  'common.notFound': 'Page not found',
  'common.notFoundDesc': 'This address does not exist or has been removed.',
  'common.goHome': 'Back to home',
  'common.language': 'Language',
  'common.prev': 'Previous',
  'common.next': 'Next',
  'common.pageOf': 'Page {page} of {total}',
  'common.empty': 'Nothing here yet',
  'common.seeAll': 'See all',
  'common.close': 'Close',
  'common.done': 'Done',
  'common.change': 'Change',

  'home.title': 'Home',
  'home.greeting': 'Hello',
  'home.subtitle': 'A snapshot of your account and services',
  'home.balance': 'Wallet balance',
  'home.balanceHint': 'Used for purchases and renewals',
  'home.quickPlans': 'Buy a plan',
  'home.quickServices': 'My services',
  'home.quickWallet': 'Wallet',
  'home.quickSupport': 'Support',
  'home.servicesTitle': 'Active services',
  'home.servicesEmpty': 'No active service yet',

  'plans.title': 'Plans',
  'plans.subtitle': 'Pick a country, category and traffic',
  'plans.chooseCountry': 'Choose a country',
  'plans.chooseCountryDesc': 'Pick the panel you want to browse plans for.',
  'plans.noCountries': 'No country available',
  'plans.noCountriesDesc': 'No panel is selling right now. Please check back later.',
  'plans.change': 'Change',
  'plans.category': 'Category',
  'plans.duration': 'Duration',
  'plans.all': 'All',
  'plans.products': 'Plans',
  'plans.noProducts': 'No plan found',
  'plans.noProductsDesc': 'Nothing matches this selection. Change the filters or check back later.',
  'plans.clearFilters': 'Clear filters',
  'plans.gb': 'GB',
  'plans.daysUnit': 'days',
  'plans.unlimitedTraffic': 'Unlimited traffic',
  'plans.unlimitedTime': 'Unlimited time',
  'plans.traffic': 'Traffic',
  'plans.custom': 'Custom volume',
  'plans.customDesc': 'Choose your own traffic and duration',
  'plans.trafficGb': 'Traffic (GB)',
  'plans.days': 'Duration (days)',
  'plans.trafficRange': '{min}–{max} GB',
  'plans.trafficMinOnly': 'At least {min} GB',
  'plans.timeRange': '{min}–{max} days',
  'plans.timeMinOnly': 'At least {min} days',
  'plans.priceEstimate': 'Estimated price',
  'plans.customUnavailable': 'Custom volume is not available for this country.',
  'plans.continue': 'Continue',
  'plans.pricesNote': 'All prices are in {unit}.',

  'checkout.title': 'Checkout',
  'checkout.plan': 'Plan',
  'checkout.country': 'Country',
  'checkout.price': 'Price',
  'checkout.username': 'Custom username',
  'checkout.usernamePlaceholder': 'e.g. mirza_user',
  'checkout.usernameHint': 'Optional; 3–33 Latin characters, starting with a letter.',
  'checkout.usernameInvalid': 'Invalid username; use Latin letters, digits and underscores, not ending with an underscore.',
  'checkout.note': 'Note',
  'checkout.notePlaceholder': 'Optional note for this service',
  'checkout.balance': 'Wallet balance',
  'checkout.shortfall': 'Shortfall',
  'checkout.pay': 'Pay from wallet',
  'checkout.topUp': 'Top up wallet',
  'checkout.processing': 'Paying…',
  'checkout.successTitle': 'Purchase complete',
  'checkout.successDesc': 'Your service was created. Manage it from My services.',
  'checkout.orderId': 'Order ID',
  'checkout.viewService': 'View service',
  'checkout.termsRequired': 'Please accept the terms in the bot before buying.',
  'checkout.channelRequired': 'Please join the announced channels before buying.',
  'checkout.featureDisabled': 'Purchases from the mini app are currently disabled.',

  'topup.title': 'Top up wallet',
  'topup.amount': 'Top-up amount (Toman)',
  'topup.minAmount': 'Minimum top-up: {amount} Toman',
  'topup.method': 'Payment method',
  'topup.methodCard': 'Card to card',
  'topup.methodCardDesc': 'Transfer to a card and send the receipt in the bot',
  'topup.methodZarinpal': 'Zarinpal',
  'topup.methodZarinpalDesc': 'Pay online with Zarinpal',
  'topup.methodAqayepardakht': 'Aqaye Pardakht',
  'topup.methodAqayepardakhtDesc': 'Pay online with Aqaye Pardakht',
  'topup.methodVariza': 'Variza',
  'topup.methodVarizaDesc': 'Pay online with Variza',
  'topup.submit': 'Continue to payment',
  'topup.disabledMethod': 'This payment method is currently unavailable.',
  'topup.invalidAmount': 'The amount is not valid.',
  'topup.cardUnavailable': 'Card-to-card payment is unavailable right now.',
  'topup.gatewayUnavailable': 'Could not create the payment link. Try another method.',
  'topup.cardInstructions': 'Transfer {amount} Toman to the card below, then send the receipt in the bot chat.',
  'topup.cardNumber': 'Card number',
  'topup.cardName': 'Holder',
  'topup.sendReceipt': 'Send receipt in bot',
  'topup.gatewayInstructions': 'Complete the payment on the gateway page, then return to the mini app.',
  'topup.openGateway': 'Open payment gateway',
  'topup.waiting': 'Waiting for payment',
  'topup.waitingDesc': 'The payment status is checked automatically after you pay.',
  'topup.checkNow': 'Check status',
  'topup.checking': 'Checking…',
  'topup.notConfirmed': 'The payment is not confirmed yet. If you paid, check again in a moment.',
  'topup.confirmed': 'Top-up received',
  'topup.confirmedDesc': 'Your wallet balance has been updated.',
  'topup.newPayment': 'New payment',

  'services.title': 'My services',
  'services.subtitle': 'Your active and expired services',
  'services.searchPlaceholder': 'Search username…',
  'services.empty': 'No service found',
  'services.emptyDesc': 'You have not purchased yet, or nothing matches this username.',
  'services.count': '{count} services',

  'service.title': 'Service details',
  'service.notFound': 'Service not found',
  'service.notFoundDesc': 'This service was removed or does not belong to your account.',
  'service.traffic': 'Traffic',
  'service.total': 'Total',
  'service.used': 'Used',
  'service.remaining': 'Remaining',
  'service.expire': 'Expiry date',
  'service.status': 'Status',
  'service.lastUpdate': 'Last update',
  'service.online': 'Last connection',
  'service.configs': 'Configs',
  'service.noConfigs': 'No config to display',
  'service.qr': 'Subscription QR',

  'wallet.title': 'Wallet',
  'wallet.subtitle': 'Your balance and payments',
  'wallet.empty': 'No payment history',
  'wallet.emptyDesc': 'Transactions appear here after your first top-up or purchase.',
  'wallet.history': 'Payment history',

  'account.title': 'My account',
  'account.subtitle': 'Account information and settings',
  'account.invite': 'Invite code',
  'account.phone': 'Phone number',
  'account.memberSince': 'Member since',
  'account.orders': 'Orders',
  'account.payments': 'Payments',
  'account.group': 'Account type',
  'account.language': 'App language',
  'account.about': 'About',
  'account.aboutDesc': 'The official Mirza mini app for managing services and purchases in Telegram.',
  'account.version': 'Version',

  'support.title': 'Support',
  'support.subtitle': 'Tickets and service help',
  'support.empty': 'Support is coming soon',
  'support.emptyDesc': 'Opening tickets and reading replies will be added to this screen.',

  'auth.checking': 'Checking your account…',
  'auth.openInTelegram': 'Open this app inside Telegram',
  'auth.openInTelegramDesc': 'Automatic sign-in only works when the mini app runs inside Telegram.',
  'auth.failed': 'Sign-in failed',
  'auth.retry': 'Try signing in again',

  'errors.title': 'Error',
  'errors.network': 'Could not reach the server.',
  'errors.blocked': 'Your account is blocked. Please contact support.',
  'errors.rateLimited': 'Too many requests. Try again in a moment.',
  'errors.unauthorized': 'Your session expired. Please sign in again.',
  'errors.server': 'Server error. Please try again.',
  'errors.unknown': 'Something went wrong.',

  'status.active': 'Active',
  'status.disabled': 'Disabled',
  'status.expired': 'Expired',
  'status.limited': 'Traffic used up',
  'status.onHold': 'On hold',
  'status.unknown': 'Unknown',
}

const dictionaries: Record<Lang, Record<TranslationKey, string>> = { fa, en }

export type TFunction = (key: TranslationKey, params?: Record<string, string | number>) => string

interface I18nContextValue {
  lang: Lang
  dir: Dir
  t: TFunction
  setLang: (lang: Lang) => void
}

const I18nContext = createContext<I18nContextValue | null>(null)

function readStoredLang(): Lang {
  try {
    const stored = localStorage.getItem(LANG_STORAGE_KEY)
    if (stored === 'fa' || stored === 'en') return stored
  } catch {
    // Storage unavailable: fall through to the default.
  }
  return 'fa'
}

function interpolate(template: string, params?: Record<string, string | number>): string {
  if (!params) return template
  return template.replace(/\{(\w+)\}/g, (match, key: string) =>
    key in params ? String(params[key]) : match,
  )
}

export function I18nProvider({ children }: { children: ReactNode }) {
  const [lang, setLangState] = useState<Lang>(readStoredLang)

  useLayoutEffect(() => {
    const dir: Dir = lang === 'fa' ? 'rtl' : 'ltr'
    document.documentElement.lang = lang
    document.documentElement.dir = dir
    try {
      localStorage.setItem(LANG_STORAGE_KEY, lang)
    } catch {
      // Ignore storage failures.
    }
  }, [lang])

  const setLang = useCallback((next: Lang) => {
    setLangState(next)
  }, [])

  const t = useCallback<TFunction>(
    (key, params) => interpolate(dictionaries[lang][key] ?? fa[key] ?? key, params),
    [lang],
  )

  const value = useMemo<I18nContextValue>(
    () => ({ lang, dir: lang === 'fa' ? 'rtl' : 'ltr', t, setLang }),
    [lang, t, setLang],
  )

  return <I18nContext.Provider value={value}>{children}</I18nContext.Provider>
}

export function useI18n(): I18nContextValue {
  const context = useContext(I18nContext)
  if (!context) throw new Error('useI18n must be used inside <I18nProvider>')
  return context
}
