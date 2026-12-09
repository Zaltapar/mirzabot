import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  CheckCircle2,
  ChevronRight,
  Copy,
  Globe2,
  History,
  Languages,
  LifeBuoy,
  LogOut,
  Megaphone,
  Monitor,
  Moon,
  Palette,
  Share2,
  ShieldCheck,
  Sun,
  UserRound,
  Users,
} from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Link, useNavigate } from 'react-router'
import { toast } from 'sonner'

import { AgentEntry } from '../components/agent/agent-entry'
import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { ConfirmSheet } from '../components/service/confirm-sheet'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '../components/ui/card'
import { Skeleton } from '../components/ui/skeleton'
import { ErrorState } from '../components/ui/state'
import { acceptTerms, logoutSession } from '../lib/account-actions'
import { getBotLink } from '../lib/bot-link'
import { copyText } from '../lib/clipboard'
import { formatJalaliDate } from '../lib/dates'
import { apiErrorMessage } from '../lib/error-message'
import { formatNumber } from '../lib/format'
import { clearIdentityStorage } from '../lib/identity'
import { useI18n, type Lang } from '../lib/i18n'
import {
  queryKeys,
  useChannelCheck,
  useFeatureStatus,
  useTerms,
  useUserInfo,
} from '../lib/queries'
import { useSession } from '../lib/session'
import { getWebApp, getUser, haptic, openTelegramLink } from '../lib/telegram'
import { useTheme, type ThemePreference } from '../lib/theme'
import type { ChannelCheck } from '../lib/types'

const languages: Array<{ value: Lang; label: string }> = [
  { value: 'fa', label: 'فارسی' },
  { value: 'en', label: 'English' },
]

function InfoRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-border py-2 text-sm last:border-b-0">
      <span className="shrink-0 text-muted-foreground">{label}</span>
      <span className="min-w-0 truncate text-end font-medium">{children}</span>
    </div>
  )
}

/** `join` is the invite URL; `id` may be a @handle or a numeric chat id. */
function channelUrl(channel: ChannelCheck['channels'][number]): string {
  const candidates = [channel.join, channel.id]
  for (const raw of candidates) {
    const value = String(raw ?? '').trim()
    if (!value) continue
    if (/^https?:\/\//i.test(value)) return value
    if (/^t\.me\//i.test(value)) return `https://${value}`
    if (value.startsWith('@')) return `https://t.me/${value.slice(1)}`
    if (/^[A-Za-z0-9_]{4,32}$/.test(value)) return `https://t.me/${value}`
  }
  return ''
}

/**
 * Per-channel fields added by the channel_check action. `checkable` is false
 * for invite links the bot cannot resolve, and `error` carries the safe reason
 * when Telegram rejected the membership lookup.
 */
type ChannelStatus = ChannelCheck['channels'][number] & {
  chat_id?: string
  checkable?: boolean
  error?: string
}

const themeIcons = { auto: Monitor, light: Sun, dark: Moon } as const

export function AccountScreen() {
  const { t, lang, setLang } = useI18n()
  const { theme, setTheme } = useTheme()
  const session = useSession()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const ready = session.status === 'ready'

  const userInfo = useUserInfo(ready)
  const featureStatus = useFeatureStatus(ready)
  const terms = useTerms(ready)
  const channelCheck = useChannelCheck(ready && featureStatus.data?.channel_check === true)
  // The channel_check payload also carries per-channel `checkable`/`error`
  // fields that the shared ChannelCheck type does not model yet.
  const channelStatuses: ChannelStatus[] = channelCheck.data?.channels ?? []
  const [logoutOpen, setLogoutOpen] = useState(false)

  const refreshChannelCheck = () => {
    haptic.selection()
    // Invalidate rather than refetch a snapshot: the active query refetches and
    // the per-channel badges plus the overall status update from the fresh
    // response without a page reload.
    void queryClient.invalidateQueries({ queryKey: queryKeys.channelCheck })
  }

  const themes: Array<{ value: ThemePreference; label: string }> = [
    { value: 'auto', label: t('theme.auto') },
    { value: 'light', label: t('theme.light') },
    { value: 'dark', label: t('theme.dark') },
  ]

  const telegramUser = getUser()
  const displayName =
    [telegramUser?.first_name, telegramUser?.last_name].filter(Boolean).join(' ') ||
    t('account.user')
  const initials = (telegramUser?.first_name ?? 'M').trim().slice(0, 1).toUpperCase()

  const accept = useMutation({
    mutationFn: acceptTerms,
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('account.termsAcceptedToast'))
      void queryClient.invalidateQueries({ queryKey: queryKeys.terms })
      void queryClient.invalidateQueries({ queryKey: queryKeys.featureStatus })
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(apiErrorMessage(error, t))
    },
  })

  const logout = useMutation({
    mutationFn: logoutSession,
    onSuccess: () => {
      // Token, cached subscription links, QR source and bot link all belong to
      // the account that just logged out.
      clearIdentityStorage()
      queryClient.clear()
      haptic.notification('success')
      toast.success(t('account.logoutSuccess'))
      const webApp = getWebApp()
      if (webApp?.close) webApp.close()
      else navigate('/', { replace: true })
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(apiErrorMessage(error, t))
    },
  })

  const copyInvite = async (code: string) => {
    const ok = await copyText(code)
    if (ok) {
      haptic.notification('success')
      toast.success(t('account.referralCopied'))
    } else {
      haptic.notification('error')
      toast.error(t('service.copyFailed'))
    }
  }

  const shareInvite = (code: string) => {
    haptic.selection()
    const botLink = getBotLink()
    const inviteUrl = botLink ? `${botLink}?start=${encodeURIComponent(code)}` : ''
    const shareText = t('account.shareText', { code })
    openTelegramLink(
      `https://t.me/share/url?url=${encodeURIComponent(inviteUrl || shareText)}&text=${encodeURIComponent(shareText)}`,
    )
  }

  return (
    <Page title={t('account.title')} subtitle={t('account.subtitle')}>
      {session.status !== 'ready' ? (
        <SessionNotice rows={1} icon={UserRound} />
      ) : (
        <>
          <Card>
            <CardContent className="p-4">
              <div className="flex items-center gap-3">
                {telegramUser?.photo_url ? (
                  <img
                    src={telegramUser.photo_url}
                    alt=""
                    loading="lazy"
                    referrerPolicy="no-referrer"
                    className="size-14 shrink-0 rounded-full border border-border object-cover"
                  />
                ) : (
                  <span
                    aria-hidden
                    className="flex size-14 shrink-0 items-center justify-center rounded-full bg-primary/10 text-lg font-bold text-primary"
                  >
                    {initials}
                  </span>
                )}
                <div className="min-w-0 flex-1">
                  <p className="truncate text-base font-bold">{displayName}</p>
                  {telegramUser?.username ? (
                    <bdi dir="ltr" className="block truncate text-xs text-muted-foreground">
                      @{telegramUser.username}
                    </bdi>
                  ) : null}
                  {telegramUser?.id ? (
                    <p className="mt-0.5 flex items-center gap-1 text-[11px] text-muted-foreground">
                      {t('account.id')}:
                      <bdi dir="ltr" className="font-mono">
                        {telegramUser.id}
                      </bdi>
                    </p>
                  ) : null}
                </div>
                {userInfo.data?.group_type ? (
                  <Badge variant="muted" className="shrink-0 self-start">
                    <Users className="size-3" aria-hidden />
                    {userInfo.data.group_type}
                  </Badge>
                ) : null}
              </div>

              {userInfo.isPending ? (
                <div className="mt-4 grid grid-cols-3 gap-2">
                  {Array.from({ length: 3 }, (_, index) => (
                    <Skeleton key={index} className="h-16 rounded-xl" />
                  ))}
                </div>
              ) : userInfo.isError ? (
                <div className="mt-4">
                  <ErrorState
                    title={t('errors.title')}
                    message={apiErrorMessage(userInfo.error, t)}
                    retryLabel={t('common.retry')}
                    onRetry={() => void userInfo.refetch()}
                  />
                </div>
              ) : userInfo.data ? (
                <>
                  <dl className="mt-4 grid grid-cols-3 gap-2 text-center">
                    {[
                      {
                        label: t('account.balance'),
                        value: `${formatNumber(Number(userInfo.data.balance) || 0, lang)}`,
                        unit: t('common.toman'),
                      },
                      {
                        label: t('account.services'),
                        value: formatNumber(Number(userInfo.data.count_order) || 0, lang),
                      },
                      {
                        label: t('account.invoices'),
                        value: formatNumber(Number(userInfo.data.count_payment) || 0, lang),
                      },
                    ].map((stat) => (
                      <div key={stat.label} className="rounded-xl bg-muted/60 px-2 py-2">
                        <dt className="truncate text-[10px] text-muted-foreground">{stat.label}</dt>
                        <dd className="mt-0.5 truncate text-sm font-bold tabular-nums">
                          {stat.value}
                          {stat.unit ? (
                            <span className="ms-1 text-[9px] font-normal text-muted-foreground">
                              {stat.unit}
                            </span>
                          ) : null}
                        </dd>
                      </div>
                    ))}
                  </dl>

                  <div className="mt-3">
                    <InfoRow label={t('account.phone')}>
                      <bdi dir="ltr" className="font-mono">
                        {userInfo.data.phone || t('common.unknown')}
                      </bdi>
                    </InfoRow>
                    <InfoRow label={t('account.memberSince')}>
                      {formatJalaliDate(userInfo.data.time_join, lang) || t('common.unknown')}
                    </InfoRow>
                    <InfoRow label={t('account.referredCount')}>
                      {formatNumber(Number(userInfo.data.affiliatescount) || 0, lang)}
                    </InfoRow>
                  </div>

                  <div className="mt-3 rounded-xl border border-border bg-background/60 p-3">
                    <p className="text-[11px] text-muted-foreground">{t('account.invite')}</p>
                    <div className="mt-1 flex items-center gap-1">
                      <bdi
                        dir="ltr"
                        className="min-w-0 flex-1 truncate rounded-lg bg-muted px-2 py-1.5 font-mono text-sm font-semibold"
                      >
                        {userInfo.data.codeInvitation || '—'}
                      </bdi>
                      <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('common.copy')}
                        disabled={!userInfo.data.codeInvitation}
                        onClick={() => void copyInvite(userInfo.data!.codeInvitation)}
                      >
                        <Copy className="size-4" aria-hidden />
                      </Button>
                      <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('account.referralShare')}
                        disabled={!userInfo.data.codeInvitation}
                        onClick={() => shareInvite(userInfo.data!.codeInvitation)}
                      >
                        <Share2 className="size-4" aria-hidden />
                      </Button>
                    </div>
                  </div>
                </>
              ) : null}
            </CardContent>
          </Card>

          <Card className="mt-3">
            <CardHeader className="pb-2">
              <CardTitle className="flex items-center gap-2 text-sm">
                <Languages className="size-4 text-primary" aria-hidden />
                {t('account.language')}
              </CardTitle>
            </CardHeader>
            <CardContent>
              <div className="flex gap-2">
                {languages.map(({ value, label }) => (
                  <Button
                    key={value}
                    variant={lang === value ? 'primary' : 'outline'}
                    size="sm"
                    aria-pressed={lang === value}
                    onClick={() => {
                      haptic.selection()
                      setLang(value)
                    }}
                  >
                    {value === 'fa' ? <Globe2 className="size-4" aria-hidden /> : null}
                    {label}
                  </Button>
                ))}
              </div>
              <p className="mt-2 text-[11px] leading-5 text-muted-foreground">
                {t('account.languageHint')}
              </p>
            </CardContent>
          </Card>

          <Card className="mt-3">
            <CardHeader className="pb-2">
              <CardTitle className="flex items-center gap-2 text-sm">
                <Palette className="size-4 text-primary" aria-hidden />
                {t('account.theme')}
              </CardTitle>
            </CardHeader>
            <CardContent>
              <div className="flex gap-2">
                {themes.map(({ value, label }) => {
                  const Icon = themeIcons[value]
                  return (
                    <Button
                      key={value}
                      variant={theme === value ? 'primary' : 'outline'}
                      size="sm"
                      aria-pressed={theme === value}
                      onClick={() => {
                        haptic.selection()
                        setTheme(value)
                      }}
                    >
                      <Icon className="size-4" aria-hidden />
                      {label}
                    </Button>
                  )
                })}
              </div>
              <p className="mt-2 text-[11px] leading-5 text-muted-foreground">
                {t('account.themeHint')}
              </p>
            </CardContent>
          </Card>

          {terms.data?.required ? (
            <Card className="mt-3">
              <CardHeader className="pb-2">
                <CardTitle className="flex items-center gap-2 text-sm">
                  <ShieldCheck className="size-4 text-primary" aria-hidden />
                  {t('account.terms')}
                  {terms.data.accepted ? (
                    <Badge variant="success" className="ms-auto">
                      <CheckCircle2 className="size-3" aria-hidden />
                      {t('account.termsAccepted')}
                    </Badge>
                  ) : null}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-2">
                <div className="max-h-36 overflow-y-auto whitespace-pre-line rounded-xl bg-muted/50 p-2.5 text-[11px] leading-5 text-muted-foreground">
                  {terms.data.text || t('common.empty')}
                </div>
                {!terms.data.accepted ? (
                  <>
                    <p className="text-[11px] text-amber-600 dark:text-amber-400">
                      {t('account.termsRequired')}
                    </p>
                    <Button
                      size="sm"
                      className="w-full"
                      disabled={accept.isPending}
                      onClick={() => accept.mutate()}
                    >
                      {accept.isPending ? t('common.loading') : t('account.acceptTerms')}
                    </Button>
                  </>
                ) : null}
              </CardContent>
            </Card>
          ) : null}

          {featureStatus.data?.channel_check ? (
            <Card className="mt-3">
              <CardHeader className="pb-2">
                <CardTitle className="flex items-center gap-2 text-sm">
                  <Megaphone className="size-4 text-primary" aria-hidden />
                  {t('account.channel')}
                  {channelCheck.data?.required ? (
                    <Badge
                      variant={channelCheck.data.joined ? 'success' : 'warning'}
                      className="ms-auto"
                    >
                      {channelCheck.data.joined
                        ? t('account.channelJoined')
                        : t('account.channelNotJoined')}
                    </Badge>
                  ) : null}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-2">
                {channelCheck.isPending ? (
                  <Skeleton className="h-10 w-full rounded-xl" />
                ) : channelCheck.isError ? (
                  <div className="flex items-center justify-between gap-2">
                    <p className="min-w-0 flex-1 text-[11px] text-destructive">
                      {apiErrorMessage(channelCheck.error, t)}
                    </p>
                    <Button variant="outline" size="sm" onClick={refreshChannelCheck}>
                      {t('common.retry')}
                    </Button>
                  </div>
                ) : (
                  <>
                    {channelCheck.data?.required ? (
                      channelStatuses.map((channel) => {
                        const url = channelUrl(channel)
                        const notCheckable = channel.checkable === false
                        return (
                          <div
                            key={`${channel.id}-${channel.remark}`}
                            data-testid={`channel-${channel.id}`}
                            className="rounded-xl border border-border bg-background p-2.5"
                          >
                            <div className="flex items-center justify-between gap-2">
                              <div className="min-w-0 flex-1">
                                <p className="truncate text-xs font-medium">
                                  {channel.remark || channel.id}
                                </p>
                                {channel.remark && channel.id && channel.remark !== channel.id ? (
                                  <bdi
                                    dir="ltr"
                                    className="block truncate text-[10px] text-muted-foreground"
                                  >
                                    {channel.id}
                                  </bdi>
                                ) : null}
                              </div>
                              {channel.joined ? (
                                <Badge variant="success">{t('account.channelJoined')}</Badge>
                              ) : notCheckable ? (
                                <Badge variant="warning">{t('account.channelUncheckable')}</Badge>
                              ) : (
                                <Badge variant="warning">{t('account.channelNotJoined')}</Badge>
                              )}
                            </div>
                            {channel.error ? (
                              <p className="mt-1 text-[11px] leading-5 text-destructive">
                                {channel.error}
                              </p>
                            ) : null}
                            {!channel.joined && url ? (
                              <Button
                                variant="outline"
                                size="sm"
                                className="mt-2 w-full"
                                onClick={() => openTelegramLink(url)}
                              >
                                {t('account.join')}
                              </Button>
                            ) : null}
                          </div>
                        )
                      })
                    ) : (
                      <p className="text-[11px] text-muted-foreground">
                        {t('account.channelNone')}
                      </p>
                    )}
                    <Button
                      variant="ghost"
                      size="sm"
                      className="w-full"
                      disabled={channelCheck.isFetching}
                      onClick={refreshChannelCheck}
                    >
                      {channelCheck.isFetching
                        ? t('account.channelChecking')
                        : t('account.channelCheck')}
                    </Button>
                  </>
                )}
              </CardContent>
            </Card>
          ) : null}

          {userInfo.data?.is_agent === true ? <AgentEntry className="mt-3" /> : null}

          <Link
            to="/history"
            onClick={() => haptic.selection()}
            className="mt-3 flex items-center gap-3 rounded-2xl border border-border bg-card p-4 shadow-sm transition-colors hover:bg-muted"
          >
            <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary">
              <History className="size-4" aria-hidden />
            </span>
            <span className="min-w-0 flex-1">
              <span className="block text-sm font-medium">{t('history.entry')}</span>
              <span className="block truncate text-[11px] text-muted-foreground">
                {t('history.entryHint')}
              </span>
            </span>
            <ChevronRight
              className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
              aria-hidden
            />
          </Link>

          <Link
            to="/support"
            onClick={() => haptic.selection()}
            className="mt-3 flex items-center gap-3 rounded-2xl border border-border bg-card p-4 shadow-sm transition-colors hover:bg-muted"
          >
            <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary">
              <LifeBuoy className="size-4" aria-hidden />
            </span>
            <span className="min-w-0 flex-1">
              <span className="block text-sm font-medium">{t('account.support')}</span>
              <span className="block truncate text-[11px] text-muted-foreground">
                {t('account.supportHint')}
              </span>
            </span>
            <ChevronRight
              className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
              aria-hidden
            />
          </Link>

          <Button
            variant="outline"
            className="mt-3 w-full text-destructive"
            onClick={() => setLogoutOpen(true)}
          >
            <LogOut className="size-4" aria-hidden />
            {t('account.logout')}
          </Button>
        </>
      )}

      {logoutOpen ? (
        <ConfirmSheet
          title={t('account.logoutTitle')}
          description={t('account.logoutWarning')}
          confirmLabel={t('account.logout')}
          destructive
          pending={logout.isPending}
          onConfirm={() => logout.mutate()}
          onClose={() => setLogoutOpen(false)}
        />
      ) : null}
    </Page>
  )
}
