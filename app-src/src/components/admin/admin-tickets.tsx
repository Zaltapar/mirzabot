import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  ChevronLeft,
  ChevronRight,
  LifeBuoy,
  MessageSquareText,
  Search,
} from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { toast } from 'sonner'

import { adminTicketClose, adminTicketReply } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { formatJalaliDate } from '../../lib/dates'
import { apiErrorMessage } from '../../lib/error-message'
import { formatNumber, toLatinDigits } from '../../lib/format'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { useAdminTicketDetail, useAdminTickets } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

const PAGE_LIMIT = 10

const TICKET_STATUS_OPTIONS: Array<{ value: string; labelKey: TranslationKey }> = [
  { value: 'Unseen', labelKey: 'admin.ticketStatusUnseen' },
  { value: 'Answered', labelKey: 'admin.ticketStatusAnswered' },
  { value: 'Pending', labelKey: 'admin.ticketStatusPending' },
  { value: 'Customerresponse', labelKey: 'admin.ticketStatusCustomerResponse' },
  { value: 'close', labelKey: 'admin.ticketStatusClose' },
]

function ticketStatusKey(status: string): TranslationKey | null {
  const normalized = status.trim().toLowerCase()
  if (normalized === 'unseen') return 'admin.ticketStatusUnseen'
  if (normalized === 'answered') return 'admin.ticketStatusAnswered'
  if (normalized === 'pending') return 'admin.ticketStatusPending'
  if (normalized === 'customerresponse') return 'admin.ticketStatusCustomerResponse'
  if (normalized === 'close' || normalized === 'closed') return 'admin.ticketStatusClose'
  return null
}

function ticketErrorText(error: unknown, t: TFunction): string | null {
  if (error instanceof ApiError) {
    if (error.message === 'already_answered') return t('admin.ticketAlreadyAnswered')
    if (error.message === 'ticket_closed') return t('admin.ticketClosed')
  }
  return null
}

function InfoRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-border py-2 text-sm last:border-b-0">
      <span className="shrink-0 text-muted-foreground">{label}</span>
      <span className="min-w-0 truncate text-end font-medium">{children}</span>
    </div>
  )
}

/**
 * Support inbox section: status chips (Unseen/Answered/Pending/
 * Customerresponse/close), search, paged ticket list and detail sheet with
 * full text/result, reply composer and ConfirmSheet-gated close. Guarded
 * 409 codes (`already_answered`, `ticket_closed`) render inline and keep the
 * sheet open.
 */
export function AdminTickets() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const [query, setQuery] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [selectedTracking, setSelectedTracking] = useState<string | null>(null)
  const [replyText, setReplyText] = useState('')
  const [replyError, setReplyError] = useState('')
  const [actionError, setActionError] = useState('')
  const [closeConfirm, setCloseConfirm] = useState<string | null>(null)
  const [closeError, setCloseError] = useState('')

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  useEffect(() => {
    setPage(1)
  }, [search, status])

  const tickets = useAdminTickets(true, {
    q: search,
    status,
    page,
    limit: PAGE_LIMIT,
  })
  const rows = tickets.data?.items ?? []
  const total = tickets.data?.total ?? rows.length
  const pages = tickets.data?.pages ?? 0
  const totalPages = Math.max(pages, 1)

  const detail = useAdminTicketDetail(selectedTracking !== null, selectedTracking ?? '')

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const reportActionError = (error: unknown, setInline: (message: string) => void) => {
    const mapped = ticketErrorText(error, t)
    const message = mapped ?? apiErrorMessage(error, t)
    setInline(message)
    haptic.notification('error')
    if (!mapped) toast.error(message)
  }

  const replyTicket = useMutation({
    mutationFn: (v: { tracking: string; text: string }) => adminTicketReply(v.tracking, v.text),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setReplyText('')
      setReplyError('')
      setActionError('')
      invalidateAdmin()
    },
    onError: (error) => reportActionError(error, setReplyError),
  })

  const closeTicket = useMutation({
    mutationFn: (tracking: string) => adminTicketClose(tracking),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setCloseConfirm(null)
      setCloseError('')
      setActionError('')
      invalidateAdmin()
    },
    onError: (error) => reportActionError(error, setCloseError),
  })

  const openDetail = (tracking: string) => {
    haptic.selection()
    setSelectedTracking(tracking)
    setReplyText('')
    setReplyError('')
    setActionError('')
    setCloseError('')
  }

  const statusLabel = (value: string): string => {
    const key = ticketStatusKey(value)
    return key ? t(key) : value || '—'
  }

  const detailData = detail.data

  return (
    <section className="space-y-3" data-testid="admin-tickets">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <LifeBuoy className="size-4 text-brand" aria-hidden />
        {t('admin.ticketsTitle')}
      </h2>

      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <Input
          id="admin-ticket-search"
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('admin.searchTickets')}
          aria-label={t('common.search')}
          className="h-11 pe-3 ps-9"
        />
      </div>

      <div
        className="flex flex-wrap gap-2"
        role="group"
        aria-label={t('admin.ticketStatusFilter')}
      >
        <button
          type="button"
          aria-pressed={status === ''}
          data-testid="admin-tickets-status-all"
          onClick={() => {
            haptic.selection()
            setStatus('')
          }}
          className={
            status === ''
              ? 'rounded-full border border-primary bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground'
              : 'rounded-full border border-border bg-card px-3 py-1.5 text-xs font-medium text-foreground hover:bg-muted'
          }
        >
          {t('admin.ticketStatusAll')}
        </button>
        {TICKET_STATUS_OPTIONS.map((option) => (
          <button
            key={option.value}
            type="button"
            aria-pressed={status === option.value}
            data-testid={`admin-tickets-status-${option.value}`}
            onClick={() => {
              haptic.selection()
              setStatus(option.value)
            }}
            className={
              status === option.value
                ? 'rounded-full border border-primary bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground'
                : 'rounded-full border border-border bg-card px-3 py-1.5 text-xs font-medium text-foreground hover:bg-muted'
            }
          >
            {t(option.labelKey)}
          </button>
        ))}
      </div>

      {tickets.isPending ? (
        <ListSkeleton rows={4} />
      ) : tickets.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(tickets.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void tickets.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={LifeBuoy}
          title={t('admin.ticketsEmpty')}
          description={t('admin.ticketsEmptyDesc')}
        />
      ) : (
        <>
          <p className="text-[11px] text-muted-foreground">
            {t('services.showingCount', {
              loaded: formatNumber(rows.length, lang),
              total: formatNumber(total, lang),
            })}
          </p>
          <ul className="space-y-2">
            {rows.map((item) => (
              <li key={item.tracking || item.id} data-testid="admin-ticket-row">
                <button
                  type="button"
                  onClick={() => openDetail(item.tracking)}
                  className="flex w-full items-start gap-3 rounded-2xl border border-border bg-card p-3 text-start shadow-sm transition-colors hover:bg-muted active:opacity-80"
                >
                  <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-tint text-brand">
                    <MessageSquareText className="size-4" aria-hidden />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex items-center justify-between gap-2">
                      <span className="truncate text-sm font-semibold">
                        {item.username || '—'}
                      </span>
                      <Badge variant={item.status === 'Answered' ? 'success' : 'muted'}>
                        {statusLabel(item.status)}
                      </Badge>
                    </span>
                    <span className="mt-0.5 flex flex-wrap items-center gap-x-2 text-[11px] text-muted-foreground">
                      <bdi dir="ltr" className="font-mono">
                        {item.tracking || '—'}
                      </bdi>
                      <span aria-hidden>·</span>
                      <span className="truncate">{item.department || '—'}</span>
                      <span aria-hidden>·</span>
                      <span>{formatJalaliDate(item.time, lang) || '—'}</span>
                    </span>
                  </span>
                  <ChevronRight
                    className="size-4 shrink-0 text-muted-foreground rtl:rotate-180"
                    aria-hidden
                  />
                </button>
              </li>
            ))}
          </ul>

          <div className="mt-4 flex items-center justify-between gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1 || tickets.isFetching}
              onClick={() => {
                haptic.selection()
                setPage((value) => Math.max(1, value - 1))
              }}
            >
              <ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />
              {t('common.prev')}
            </Button>
            <span className="text-[11px] text-muted-foreground">
              {t('common.pageOf', {
                page: formatNumber(page, lang),
                total: formatNumber(totalPages, lang),
              })}
            </span>
            <Button
              variant="outline"
              size="sm"
              disabled={pages === 0 || page >= pages || tickets.isFetching}
              onClick={() => {
                haptic.selection()
                if (pages > 0) setPage((value) => Math.min(pages, value + 1))
              }}
            >
              {t('common.next')}
              <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
            </Button>
          </div>
        </>
      )}

      {selectedTracking !== null ? (
        <Sheet
          open
          onClose={() => {
            setSelectedTracking(null)
            setReplyError('')
            setActionError('')
            setCloseError('')
          }}
          title={t('admin.ticketDetail')}
          description={
            <bdi dir="ltr" className="font-mono">
              {selectedTracking}
            </bdi>
          }
        >
          {detail.isError ? (
            <ErrorState
              title={t('errors.title')}
              message={apiErrorMessage(detail.error, t)}
              retryLabel={t('common.retry')}
              onRetry={() => void detail.refetch()}
            />
          ) : detail.isPending || !detailData ? (
            <ListSkeleton rows={4} />
          ) : (
            <div className="space-y-3" data-testid="admin-ticket-detail">
              <div>
                <InfoRow label={t('admin.ticketTracking')}>
                  <bdi dir="ltr" className="font-mono">
                    {detailData.tracking || '—'}
                  </bdi>
                </InfoRow>
                <InfoRow label={t('admin.ticketUser')}>
                  {detailData.username || detailData.id_user || '—'}
                </InfoRow>
                <InfoRow label={t('admin.ticketDepartment')}>
                  {detailData.department || '—'}
                </InfoRow>
                <InfoRow label={t('admin.ticketStatus')}>
                  <Badge variant={detailData.status === 'Answered' ? 'success' : 'muted'}>
                    {statusLabel(detailData.status)}
                  </Badge>
                </InfoRow>
                <InfoRow label={t('admin.ticketTime')}>
                  {formatJalaliDate(detailData.time, lang) || '—'}
                </InfoRow>
              </div>

              <div className="rounded-xl bg-muted/50 p-3">
                <p className="text-[11px] font-medium text-muted-foreground">
                  {t('admin.ticketText')}
                </p>
                <p className="mt-1 whitespace-pre-line text-xs leading-5">
                  {detailData.text || '—'}
                </p>
              </div>

              <div className="rounded-xl border border-border p-3">
                <p className="text-[11px] font-medium text-muted-foreground">
                  {t('admin.ticketResult')}
                </p>
                <p className="mt-1 whitespace-pre-line text-xs leading-5">
                  {detailData.result || '—'}
                </p>
              </div>

              <div className="space-y-2">
                <Label htmlFor="admin-ticket-reply">{t('admin.ticketReply')}</Label>
                <Textarea
                  id="admin-ticket-reply"
                  placeholder={t('admin.ticketReplyPlaceholder')}
                  value={replyText}
                  onChange={(event) => {
                    setReplyText(event.target.value)
                    setReplyError('')
                  }}
                />
                {replyError ? (
                  <p role="alert" className="text-[11px] text-destructive">
                    {replyError}
                  </p>
                ) : null}
                <Button
                  size="sm"
                  className="w-full"
                  disabled={!replyText.trim() || replyTicket.isPending}
                  onClick={() => {
                    if (!replyText.trim()) {
                      setReplyError(t('admin.ticketReplyRequired'))
                      return
                    }
                    setReplyError('')
                    replyTicket.mutate({
                      tracking: detailData.tracking,
                      text: replyText.trim(),
                    })
                  }}
                >
                  {replyTicket.isPending ? t('common.loading') : t('admin.ticketReply')}
                </Button>
              </div>

              {actionError ? (
                <p role="alert" className="text-[11px] text-destructive">
                  {actionError}
                </p>
              ) : null}

              <Button
                variant="outline"
                size="sm"
                className="w-full text-destructive"
                onClick={() => {
                  haptic.selection()
                  setCloseError('')
                  setActionError('')
                  setCloseConfirm(detailData.tracking)
                }}
              >
                {t('admin.closeTicket')}
              </Button>
            </div>
          )}
        </Sheet>
      ) : null}

      {closeConfirm !== null ? (
        <ConfirmSheet
          title={t('admin.closeTicket')}
          description={closeError || t('admin.closeTicketDesc')}
          confirmLabel={t('admin.closeTicket')}
          pending={closeTicket.isPending}
          destructive
          onConfirm={() => {
            setActionError('')
            closeTicket.mutate(closeConfirm)
          }}
          onClose={() => {
            setCloseConfirm(null)
            setCloseError('')
          }}
        />
      ) : null}
    </section>
  )
}
