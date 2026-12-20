import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  ArrowDown,
  ArrowLeft,
  ArrowRight,
  ArrowUp,
  Keyboard,
  Plus,
  RotateCcw,
  Trash2,
} from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import { adminKeyboardSet } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n } from '../../lib/i18n'
import { queryKeys, useAdminKeyboard } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { ErrorState, ListSkeleton } from '../ui/state'

/**
 * Content-tab keyboard editor: reorder rows and buttons, add/remove items,
 * reset the draft to the server-provided default and save the full layout.
 * Buttons are catalog keys only; labels are display-only and come from the
 * read DTO, so the editor never accepts or renders arbitrary text as markup.
 */
export function AdminKeyboard() {
  const { t, lang } = useI18n()
  const queryClient = useQueryClient()
  const keyboard = useAdminKeyboard(lang)
  const [draft, setDraft] = useState<string[][] | null>(null)
  const [saveError, setSaveError] = useState('')
  const data = keyboard.data
  const rows = draft ?? data?.rows ?? []

  const save = useMutation({
    mutationFn: (next: string[][]) => adminKeyboardSet(next, lang),
    onSuccess: (response) => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      queryClient.setQueryData(queryKeys.adminKeyboard(lang), response)
      setDraft(null)
      setSaveError('')
    },
    onError: (error) => {
      haptic.notification('error')
      setSaveError(apiErrorMessage(error, t))
    },
  })

  if (keyboard.isPending) {
    return (
      <section className="space-y-3" data-testid="admin-keyboard">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Keyboard className="size-4 text-brand" aria-hidden />
          {t('admin.keyboardTitle')}
        </h2>
        <ListSkeleton rows={3} />
      </section>
    )
  }
  if (keyboard.isError || !data) {
    return (
      <section className="space-y-3" data-testid="admin-keyboard">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Keyboard className="size-4 text-brand" aria-hidden />
          {t('admin.keyboardTitle')}
        </h2>
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(keyboard.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void keyboard.refetch()}
        />
      </section>
    )
  }

  const limits = data.limits
  const flat = rows.flat()
  const total = flat.length
  const used = new Set(flat)
  const duplicate = new Set(flat).size !== flat.length
  const invalid =
    rows.length === 0 ||
    rows.length > limits.max_rows ||
    rows.some((row) => row.length === 0 || row.length > limits.max_buttons_per_row) ||
    total > limits.max_buttons ||
    duplicate
  const changed = JSON.stringify(rows) !== JSON.stringify(data.rows)

  const labelOf = (key: string): string =>
    data.catalog.find((item) => item.key === key)?.label ?? key

  const update = (next: string[][]) => {
    setSaveError('')
    setDraft(next)
  }

  const moveRow = (rowIndex: number, delta: number) => {
    const target = rowIndex + delta
    if (target < 0 || target >= rows.length) return
    const next = rows.map((row) => [...row])
    const held = next[rowIndex]
    next[rowIndex] = next[target]
    next[target] = held
    update(next)
  }

  const removeRow = (rowIndex: number) => {
    update(rows.filter((_row, index) => index !== rowIndex))
  }

  const addRow = () => {
    if (rows.length >= limits.max_rows) return
    update([...rows, []])
  }

  const moveButton = (rowIndex: number, buttonIndex: number, delta: number) => {
    const row = rows[rowIndex]
    const target = buttonIndex + delta
    if (!row || target < 0 || target >= row.length) return
    const nextRow = [...row]
    const held = nextRow[buttonIndex]
    nextRow[buttonIndex] = nextRow[target]
    nextRow[target] = held
    update(rows.map((item, index) => (index === rowIndex ? nextRow : item)))
  }

  const removeButton = (rowIndex: number, buttonIndex: number) => {
    update(
      rows.map((row, index) =>
        index === rowIndex ? row.filter((_key, at) => at !== buttonIndex) : row,
      ),
    )
  }

  const addButton = (rowIndex: number, key: string) => {
    const row = rows[rowIndex]
    if (!row || key === '' || used.has(key)) return
    if (row.length >= limits.max_buttons_per_row || total >= limits.max_buttons) return
    update(rows.map((item, index) => (index === rowIndex ? [...item, key] : item)))
  }

  const resetToDefault = () => {
    haptic.selection()
    update(data.defaults)
  }

  return (
    <section className="space-y-3" data-testid="admin-keyboard">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-1.5 text-sm font-semibold">
          <Keyboard className="size-4 text-brand" aria-hidden />
          {t('admin.keyboardTitle')}
        </h2>
        <Badge variant="muted">
          {rows.length}/{limits.max_rows}
        </Badge>
      </div>
      <p className="text-[11px] leading-5 text-muted-foreground">{t('admin.keyboardHint')}</p>

      <div className="space-y-2">
        {rows.map((row, rowIndex) => {
          const available = data.catalog.filter((item) => !used.has(item.key))
          const rowFull = row.length >= limits.max_buttons_per_row
          const totalFull = total >= limits.max_buttons
          return (
            <div
              key={rowIndex}
              data-testid="admin-keyboard-row"
              className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-[11px] font-medium text-muted-foreground">
                  {rowIndex + 1}
                </span>
                <div className="flex flex-wrap gap-1">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={rowIndex === 0}
                    onClick={() => moveRow(rowIndex, -1)}
                  >
                    <ArrowUp className="size-3.5" aria-hidden />
                    {t('admin.keyboardMoveUp')}
                  </Button>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={rowIndex === rows.length - 1}
                    onClick={() => moveRow(rowIndex, 1)}
                  >
                    <ArrowDown className="size-3.5" aria-hidden />
                    {t('admin.keyboardMoveDown')}
                  </Button>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="text-destructive"
                    onClick={() => removeRow(rowIndex)}
                  >
                    <Trash2 className="size-3.5" aria-hidden />
                    {t('admin.keyboardRemoveRow')}
                  </Button>
                </div>
              </div>

              <div className="flex flex-wrap gap-2">
                {row.map((key, buttonIndex) => (
                  <div
                    key={`${key}-${buttonIndex}`}
                    data-testid="admin-keyboard-button"
                    className="flex flex-wrap items-center gap-1 rounded-xl border border-border bg-muted/30 p-1.5"
                  >
                    <span className="px-1 text-xs font-medium">{labelOf(key)}</span>
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      disabled={buttonIndex === 0}
                      onClick={() => moveButton(rowIndex, buttonIndex, -1)}
                    >
                      <ArrowLeft className="size-3.5 rtl:rotate-180" aria-hidden />
                      {t('admin.keyboardMoveLeft')}
                    </Button>
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      disabled={buttonIndex === row.length - 1}
                      onClick={() => moveButton(rowIndex, buttonIndex, 1)}
                    >
                      <ArrowRight className="size-3.5 rtl:rotate-180" aria-hidden />
                      {t('admin.keyboardMoveRight')}
                    </Button>
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      className="text-destructive"
                      onClick={() => removeButton(rowIndex, buttonIndex)}
                    >
                      <Trash2 className="size-3.5" aria-hidden />
                      {t('admin.keyboardRemoveButton')}
                    </Button>
                  </div>
                ))}
              </div>

              <select
                aria-label={t('admin.keyboardAddButton')}
                className="h-9 w-full rounded-xl border border-border bg-background px-2 text-xs"
                value=""
                disabled={available.length === 0 || rowFull || totalFull}
                onChange={(event) => addButton(rowIndex, event.target.value)}
              >
                <option value="">{t('admin.keyboardAddButton')}</option>
                {available.map((item) => (
                  <option key={item.key} value={item.key}>
                    {item.label}
                  </option>
                ))}
              </select>
            </div>
          )
        })}
      </div>

      <div
        data-testid="admin-keyboard-preview"
        className="space-y-2 rounded-2xl border border-dashed border-border bg-muted/20 p-3"
      >
        <p className="text-[11px] font-medium text-muted-foreground">
          {t('admin.keyboardPreview')}
        </p>
        {data.inline_mode ? (
          <p className="text-[11px] leading-5 text-muted-foreground">
            {t('admin.keyboardInlineHint')}
          </p>
        ) : null}
        {data.legacy.length > 0 ? (
          <p className="text-[11px] leading-5 text-warning-foreground">
            {t('admin.keyboardLegacy', { items: data.legacy.join(', ') })}
          </p>
        ) : null}
        {rows.length === 0 ? (
          <p className="text-xs text-muted-foreground">{t('admin.keyboardEmpty')}</p>
        ) : (
          <div className="space-y-1">
            {rows.map((row, rowIndex) => (
              <div key={rowIndex} className="flex flex-wrap justify-center gap-1">
                {row.map((key, buttonIndex) => (
                  <Badge
                    key={`${key}-${buttonIndex}`}
                    data-testid="admin-keyboard-button"
                    variant="muted"
                  >
                    {labelOf(key)}
                  </Badge>
                ))}
              </div>
            ))}
          </div>
        )}
        {duplicate ? (
          <p className="text-[11px] text-destructive">{t('admin.keyboardDuplicate')}</p>
        ) : null}
        {!changed ? (
          <p className="text-[11px] text-muted-foreground">{t('admin.keyboardNoChange')}</p>
        ) : null}
        {saveError !== '' ? (
          <p role="alert" className="text-[11px] text-destructive">
            {saveError}
          </p>
        ) : null}
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="admin-keyboard-add-row"
          disabled={rows.length >= limits.max_rows}
          onClick={addRow}
        >
          <Plus className="size-3.5" aria-hidden />
          {t('admin.keyboardAddRow')}
        </Button>
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="admin-keyboard-reset"
          onClick={resetToDefault}
        >
          <RotateCcw className="size-3.5" aria-hidden />
          {t('admin.keyboardReset')}
        </Button>
        <Button
          type="button"
          size="sm"
          className="ms-auto"
          data-testid="admin-keyboard-save"
          disabled={invalid || !changed || save.isPending}
          onClick={() => save.mutate(rows)}
        >
          {t('admin.keyboardSave')}
        </Button>
      </div>
    </section>
  )
}
