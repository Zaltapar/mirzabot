import { useMutation, useQueryClient } from '@tanstack/react-query'
import { MessageSquareText, Pencil, Search } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import { adminBotTextSet } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { toLatinDigits } from '../../lib/format'
import { useI18n } from '../../lib/i18n'
import { useAdminBotTexts } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminBotTextItem, AdminBotTextLang } from '../../lib/types'
import { useDebouncedValue } from '../../lib/use-debounced-value'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/**
 * Content tab bot texts section: language selector, debounced search and a
 * list of catalog string keys with their effective value and override badge.
 * Editing opens a sheet with Save (full text) and Reset (`'0'` leaf delete);
 * errors stay inline in the open sheet and also toast.
 */
export function AdminBotTexts() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [lang, setLang] = useState<AdminBotTextLang>('fa')
  const [query, setQuery] = useState('')
  const [editing, setEditing] = useState<AdminBotTextItem | null>(null)
  const [text, setText] = useState('')
  const [formError, setFormError] = useState('')

  const search = useDebouncedValue(toLatinDigits(query).trim(), 300)
  const botTexts = useAdminBotTexts(true, { lang, q: search })
  const langs = botTexts.data?.langs ?? []
  const rows = botTexts.data?.items ?? []

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const saveText = useMutation({
    mutationFn: (v: { lang: AdminBotTextLang; key: string; text: string }) =>
      adminBotTextSet(v.lang, v.key, v.text),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setEditing(null)
      setText('')
      setFormError('')
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setFormError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const openEdit = (item: AdminBotTextItem) => {
    haptic.selection()
    setEditing(item)
    setText(item.value)
    setFormError('')
  }

  const closeEdit = () => {
    setEditing(null)
    setText('')
    setFormError('')
  }

  const submitText = () => {
    if (!editing) return
    if (!text.trim()) {
      setFormError(t('admin.botTextRequired'))
      return
    }
    setFormError('')
    saveText.mutate({ lang, key: editing.key, text })
  }

  const resetText = () => {
    if (!editing) return
    setFormError('')
    saveText.mutate({ lang, key: editing.key, text: '0' })
  }

  return (
    <section className="space-y-3" data-testid="admin-bot-texts">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <MessageSquareText className="size-4 text-brand" aria-hidden />
        {t('admin.botTextsTitle')}
      </h2>

      <div className="space-y-1">
        <Label htmlFor="admin-bot-texts-lang">{t('admin.botTextsLang')}</Label>
        <select
          id="admin-bot-texts-lang"
          className={SELECT_CLASS}
          value={lang}
          onChange={(event) => setLang(event.target.value as AdminBotTextLang)}
        >
          {langs.map((item) => (
            <option key={item.code} value={item.code}>
              {item.label}
            </option>
          ))}
        </select>
      </div>

      <div className="relative">
        <Search
          className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
          aria-hidden
        />
        <Input
          id="admin-bot-texts-search"
          data-testid="admin-bot-texts-search"
          type="search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder={t('admin.searchBotTexts')}
          aria-label={t('common.search')}
          className="h-11 pe-3 ps-9"
        />
      </div>

      {botTexts.isPending ? (
        <ListSkeleton rows={4} />
      ) : botTexts.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(botTexts.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void botTexts.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={MessageSquareText}
          title={t('admin.botTextsEmpty')}
          description={t('admin.botTextsEmptyDesc')}
        />
      ) : (
        <ul className="space-y-2">
          {rows.map((item) => (
            <li
              key={item.key}
              data-testid="admin-bot-text-row"
              className="flex items-start justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
            >
              <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-1.5">
                  <p className="truncate text-sm font-semibold">{item.label || item.key}</p>
                  {item.overridden ? (
                    <Badge variant="success">{t('admin.botTextsOverridden')}</Badge>
                  ) : null}
                </div>
                <p
                  dir="ltr"
                  className="mt-0.5 truncate text-start font-mono text-[11px] text-muted-foreground"
                >
                  {item.key}
                </p>
                <p className="mt-1 whitespace-pre-line break-words text-xs leading-5 text-muted-foreground">
                  {item.value || '—'}
                </p>
              </div>
              <Button
                variant="outline"
                size="sm"
                disabled={saveText.isPending}
                onClick={() => openEdit(item)}
              >
                <Pencil className="size-3.5" aria-hidden />
                {t('admin.edit')}
              </Button>
            </li>
          ))}
        </ul>
      )}

      {editing ? (
        <Sheet
          open
          onClose={closeEdit}
          title={t('admin.editBotText')}
          description={
            <bdi dir="ltr" className="font-mono">
              {editing.key}
            </bdi>
          }
          footer={
            <div className="flex gap-2">
              <Button
                variant="outline"
                className="flex-1"
                disabled={saveText.isPending}
                onClick={resetText}
              >
                {t('admin.botTextsReset')}
              </Button>
              <Button
                className="flex-1"
                disabled={!text.trim() || saveText.isPending}
                onClick={submitText}
              >
                {saveText.isPending ? t('common.loading') : t('common.save')}
              </Button>
            </div>
          }
        >
          <div className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="admin-bot-text-value">{t('admin.botTextValue')}</Label>
              <Textarea
                id="admin-bot-text-value"
                value={text}
                onChange={(event) => {
                  setText(event.target.value)
                  setFormError('')
                }}
              />
              {!text.trim() ? (
                <p className="text-[11px] text-destructive">{t('admin.botTextRequired')}</p>
              ) : null}
            </div>
            {formError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {formError}
              </p>
            ) : null}
          </div>
        </Sheet>
      ) : null}
    </section>
  )
}
