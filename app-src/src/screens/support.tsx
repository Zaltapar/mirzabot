import { useMutation } from '@tanstack/react-query'
import {
  CheckCircle2,
  ChevronRight,
  LifeBuoy,
  MessageCircle,
  MessageSquareText,
  Send,
} from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import { Page } from '../components/layout/page'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '../components/ui/card'
import { Label, Textarea } from '../components/ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../components/ui/state'
import { reportIssue } from '../lib/account-actions'
import { getBotLink } from '../lib/bot-link'
import { formatJalaliDate } from '../lib/dates'
import { apiErrorMessage } from '../lib/error-message'
import { useI18n, type TranslationKey } from '../lib/i18n'
import { useFeatureStatus, useSupportTickets } from '../lib/queries'
import { useSession } from '../lib/session'
import { haptic, openTelegramLink } from '../lib/telegram'
import type { BadgeVariant } from '../lib/status'
import type { SupportTicket } from '../lib/types'

function ticketStatus(ticket: SupportTicket): {
  key: TranslationKey
  variant: BadgeVariant
} {
  switch (String(ticket.status ?? '').trim().toLowerCase()) {
    case 'answered':
      return { key: 'support.statusAnswered', variant: 'success' }
    case 'unseen':
      return { key: 'support.statusUnseen', variant: 'warning' }
    case 'pending':
    case 'seen':
      return { key: 'support.statusPending', variant: 'warning' }
    default:
      return { key: 'support.statusUnknown', variant: 'muted' }
  }
}

export function SupportScreen() {
  const { t, lang } = useI18n()
  const session = useSession()
  const ready = session.status === 'ready'
  const featureStatus = useFeatureStatus(ready)
  const tickets = useSupportTickets(ready)

  const [text, setText] = useState(() => t('support.reportTemplate'))
  const [ticketCode, setTicketCode] = useState<string | null>(null)

  const report = useMutation({
    mutationFn: () => reportIssue(text.trim()),
    onSuccess: (data) => {
      haptic.notification('success')
      toast.success(t('support.reportSent'))
      setTicketCode(data.ticket)
      setText('')
      void tickets.refetch()
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(apiErrorMessage(error, t))
    },
  })

  const botLink = getBotLink()
  const reportEnabled = featureStatus.data?.report_issue !== false
  const ticketsEnabled = featureStatus.data?.ticket_status !== false

  return (
    <Page title={t('support.title')} subtitle={t('support.subtitle')}>
      {session.status !== 'ready' ? (
        session.status === 'checking' ? (
          <ListSkeleton rows={2} />
        ) : (
          <EmptyState
            icon={LifeBuoy}
            title={t('auth.openInTelegram')}
            description={t('auth.openInTelegramDesc')}
          />
        )
      ) : (
        <>
          {reportEnabled ? (
            <Card>
              <CardHeader className="pb-2">
                <CardTitle className="flex items-center gap-2 text-sm">
                  <MessageSquareText className="size-4 text-primary" aria-hidden />
                  {t('support.reportTitle')}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-2">
                <p className="text-[11px] leading-5 text-muted-foreground">
                  {t('support.reportDesc')}
                </p>
                <Label htmlFor="support-report" className="sr-only">
                  {t('support.reportTitle')}
                </Label>
                <Textarea
                  id="support-report"
                  value={text}
                  onChange={(event) => setText(event.target.value)}
                  placeholder={t('support.reportPlaceholder')}
                  maxLength={2000}
                />
                <div className="flex items-center justify-between gap-2">
                  <span className="text-[10px] tabular-nums text-muted-foreground">
                    {text.length}/2000
                  </span>
                  <Button
                    size="sm"
                    disabled={report.isPending || text.trim().length === 0}
                    onClick={() => report.mutate()}
                  >
                    <Send className="size-3.5" aria-hidden />
                    {report.isPending ? t('common.loading') : t('support.reportSend')}
                  </Button>
                </div>
                {ticketCode ? (
                  <div className="flex items-center gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-2.5 text-xs text-emerald-700 dark:text-emerald-400">
                    <CheckCircle2 className="size-4 shrink-0" aria-hidden />
                    <span className="min-w-0 flex-1">{t('support.ticketCode')}</span>
                    <bdi dir="ltr" className="truncate font-mono font-semibold">
                      {ticketCode}
                    </bdi>
                  </div>
                ) : null}
              </CardContent>
            </Card>
          ) : null}

          {botLink ? (
            <button
              type="button"
              onClick={() => openTelegramLink(botLink)}
              className="mt-3 flex w-full items-center gap-3 rounded-2xl border border-border bg-card p-4 text-start shadow-sm transition-colors hover:bg-muted"
            >
              <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-primary">
                <MessageCircle className="size-4" aria-hidden />
              </span>
              <span className="min-w-0 flex-1">
                <span className="block text-sm font-medium">{t('support.chatBot')}</span>
                <span className="block truncate text-[11px] text-muted-foreground">
                  {t('support.chatBotHint')}
                </span>
              </span>
              <ChevronRight
                className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
                aria-hidden
              />
            </button>
          ) : null}

          {ticketsEnabled ? (
            <div className="mt-4">
              <h2 className="mb-2 flex items-center gap-2 text-sm font-semibold">
                <LifeBuoy className="size-4 text-primary" aria-hidden />
                {t('support.tickets')}
              </h2>
              {tickets.isPending ? (
                <ListSkeleton rows={2} />
              ) : tickets.isError ? (
                <ErrorState
                  title={t('errors.title')}
                  message={apiErrorMessage(tickets.error, t)}
                  retryLabel={t('common.retry')}
                  onRetry={() => void tickets.refetch()}
                />
              ) : (tickets.data ?? []).length === 0 ? (
                <EmptyState
                  icon={LifeBuoy}
                  title={t('support.ticketsEmpty')}
                  description={t('support.ticketsEmptyDesc')}
                />
              ) : (
                <ul className="space-y-2">
                  {(tickets.data ?? []).map((ticket) => {
                    const status = ticketStatus(ticket)
                    return (
                      <li
                        key={`${ticket.Tracking}-${ticket.time}`}
                        className="rounded-2xl border border-border bg-card p-3 shadow-sm"
                      >
                        <div className="flex items-center justify-between gap-2">
                          <p className="flex min-w-0 items-center gap-2 text-sm font-medium">
                            <MessageSquareText
                              className="size-4 shrink-0 text-primary"
                              aria-hidden
                            />
                            <span className="truncate">
                              {ticket.name_departman || t('support.department')}
                            </span>
                          </p>
                          <Badge variant={status.variant} className="shrink-0">
                            {t(status.key)}
                          </Badge>
                        </div>
                        <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[10px] text-muted-foreground">
                          <span>
                            {t('support.ticketCode')}:{' '}
                            <bdi dir="ltr" className="font-mono">
                              {ticket.Tracking}
                            </bdi>
                          </span>
                          <span>{formatJalaliDate(ticket.time, lang)}</span>
                        </div>
                        {ticket.text ? (
                          <p className="mt-2 whitespace-pre-line rounded-xl bg-muted/50 p-2.5 text-xs leading-5">
                            {ticket.text}
                          </p>
                        ) : null}
                        {ticket.result ? (
                          <div className="mt-2 rounded-xl border border-emerald-500/30 bg-emerald-500/5 p-2.5">
                            <p className="text-[10px] font-medium text-emerald-600 dark:text-emerald-400">
                              {t('support.answer')}
                            </p>
                            <p className="mt-1 whitespace-pre-line text-xs leading-5">
                              {ticket.result}
                            </p>
                          </div>
                        ) : (
                          <p className="mt-2 text-[10px] text-muted-foreground">
                            {t('support.noAnswer')}
                          </p>
                        )}
                      </li>
                    )
                  })}
                </ul>
              )}
            </div>
          ) : null}
        </>
      )}
    </Page>
  )
}
