import { useMutation, useQueryClient } from '@tanstack/react-query'
import { UserCog } from 'lucide-react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminAccountCreate,
  adminAccountDelete,
  adminAccountUpdate,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { useAdminAccounts } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminAccount, AdminAccountRule } from '../../lib/types'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'
import { ConfirmSheet } from '../service/confirm-sheet'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

const RULE_VALUES: readonly AdminAccountRule[] = ['administrator', 'Seller', 'support']

const RULE_LABEL_KEYS: Record<AdminAccountRule, TranslationKey> = {
  administrator: 'admin.accountRole.administrator',
  Seller: 'admin.accountRole.Seller',
  support: 'admin.accountRole.support',
}

/** Literal dictionary key for a server rule, or null for an unknown value. */
function ruleLabelKey(rule: string): TranslationKey | null {
  return Object.prototype.hasOwnProperty.call(RULE_LABEL_KEYS, rule)
    ? RULE_LABEL_KEYS[rule as AdminAccountRule]
    : null
}

function ruleLabel(rule: string, t: TFunction): string {
  const labelKey = ruleLabelKey(rule)
  return labelKey ? t(labelKey) : rule
}

/**
 * One stored idempotency key per delete attempt, scoped to
 * `admin-account-delete`. The intent carries the exact admin id. A new
 * confirmation sheet bumps the serial; retrying the still-open sheet reuses
 * the key and a successful delete clears it.
 */
function useAttemptKeys() {
  const serialRef = useRef(0)
  const keysRef = useRef(new Map<string, string>())
  const beginAttempt = (): number => {
    serialRef.current += 1
    return serialRef.current
  }
  const attemptKey = (serial: number, intent: string): string => {
    const cacheId = `${serial}|${intent}`
    const existing = keysRef.current.get(cacheId)
    if (existing) return existing
    const intentKey = JSON.stringify({ serial, intent })
    const key = persistentIdempotencyKey('admin-account-delete', intentKey)
    keysRef.current.set(cacheId, key)
    return key
  }
  const clearAttempt = (serial: number, intent: string): void => {
    keysRef.current.delete(`${serial}|${intent}`)
    clearIdempotencyKey('admin-account-delete', JSON.stringify({ serial, intent }))
  }
  return { beginAttempt, attemptKey, clearAttempt }
}

interface AccountDeleteConfirm {
  account: AdminAccount
  serial: number
  intent: string
}

function accountErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'already_exists') return t('admin.accountExists')
    if (error.message === 'busy') return t('admin.accountBusy')
    if (error.message === 'cannot_demote_self' || error.message === 'cannot_delete_self') {
      return t('admin.accountCannotModifySelf')
    }
    if (error.message === 'last_administrator') return t('admin.accountLastAdministrator')
    if (error.message === 'not_found') return t('admin.accountNotFound')
    if (error.message === 'already_deleted') return t('admin.alreadyDeleted')
  }
  return apiErrorMessage(error, t)
}

/**
 * Accounts tab: admin account list with inline create form, edit-role sheet
 * and keyed delete ConfirmSheet. Self rows are visibly not editable and the
 * server still enforces its own 409s; delete errors stay in the open sheet so
 * the admin can retry with the same idempotency key.
 */
export function AdminAccounts() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const keys = useAttemptKeys()
  const [idInput, setIdInput] = useState('')
  const [ruleInput, setRuleInput] = useState<AdminAccountRule>('administrator')
  const [createError, setCreateError] = useState('')
  const [editAccount, setEditAccount] = useState<AdminAccount | null>(null)
  const [editRule, setEditRule] = useState<AdminAccountRule>('administrator')
  const [editError, setEditError] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState<AccountDeleteConfirm | null>(null)
  const [deleteError, setDeleteError] = useState('')

  const accounts = useAdminAccounts(true)
  const rows = accounts.data?.items ?? []

  const invalidateAdmin = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin'] })
  }

  const createAccount = useMutation({
    mutationFn: () => adminAccountCreate(idInput, ruleInput),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setIdInput('')
      setCreateError('')
      invalidateAdmin()
    },
    onError: (error) => {
      const message = accountErrorText(error, t)
      setCreateError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const updateAccount = useMutation({
    mutationFn: (v: { account: AdminAccount; rule: AdminAccountRule }) =>
      adminAccountUpdate(v.account.id_admin, v.rule),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      setEditAccount(null)
      setEditError('')
      invalidateAdmin()
    },
    onError: (error) => {
      const message = accountErrorText(error, t)
      setEditError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const deleteAccount = useMutation({
    mutationFn: (v: AccountDeleteConfirm) =>
      adminAccountDelete(v.account.id_admin, keys.attemptKey(v.serial, v.intent)),
    onSuccess: (_data, v) => {
      keys.clearAttempt(v.serial, v.intent)
      haptic.notification('success')
      toast.success(t('admin.operationDone'))
      invalidateAdmin()
      setDeleteConfirm(null)
      setDeleteError('')
    },
    onError: (error) => {
      const message = accountErrorText(error, t)
      setDeleteError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const openEdit = (account: AdminAccount) => {
    haptic.selection()
    setEditAccount(account)
    setEditRule(
      RULE_VALUES.includes(account.rule as AdminAccountRule)
        ? (account.rule as AdminAccountRule)
        : 'administrator',
    )
    setEditError('')
  }

  const openDelete = (account: AdminAccount) => {
    haptic.selection()
    setDeleteError('')
    setDeleteConfirm({
      account,
      serial: keys.beginAttempt(),
      intent: JSON.stringify({ id_admin: account.id_admin }),
    })
  }

  return (
    <section className="space-y-3" data-testid="admin-accounts">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <UserCog className="size-4 text-brand" aria-hidden />
        {t('admin.accountsTitle')}
      </h2>

      {accounts.isPending ? (
        <ListSkeleton rows={3} />
      ) : accounts.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(accounts.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void accounts.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={UserCog}
          title={t('admin.accountEmpty')}
          description={t('admin.accountEmptyDesc')}
        />
      ) : (
        <ul className="space-y-2">
          {rows.map((account) => (
            <li
              key={account.id_admin}
              data-testid="admin-account-row"
              className="flex items-start justify-between gap-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
            >
              <div className="min-w-0 flex-1">
                <p
                  dir="ltr"
                  className="truncate text-start font-mono text-sm font-semibold"
                >
                  {account.id_admin}
                </p>
                <p className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-muted-foreground">
                  <span>{ruleLabel(account.rule, t)}</span>
                  {account.is_self ? (
                    <span className="rounded-full bg-muted px-2 py-0.5">
                      {t('admin.accountSelf')}
                    </span>
                  ) : null}
                </p>
              </div>
              <div className="flex shrink-0 flex-col gap-1 sm:flex-row">
                <Button
                  variant="outline"
                  size="sm"
                  data-testid={`admin-account-edit-${account.id_admin}`}
                  disabled={account.is_self}
                  onClick={() => openEdit(account)}
                >
                  {t('admin.accountEdit')}
                </Button>
                <Button
                  variant="outline"
                  size="sm"
                  className="text-destructive"
                  data-testid={`admin-account-delete-${account.id_admin}`}
                  aria-label={t('admin.accountDelete')}
                  disabled={account.is_self || deleteAccount.isPending}
                  onClick={() => openDelete(account)}
                >
                  {t('common.delete')}
                </Button>
              </div>
            </li>
          ))}
        </ul>
      )}

      <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
        <h3 className="text-xs font-semibold">{t('admin.accountAdd')}</h3>
        <div className="space-y-1">
          <Label htmlFor="admin-account-id">{t('admin.accountId')}</Label>
          <Input
            id="admin-account-id"
            dir="ltr"
            inputMode="numeric"
            autoComplete="off"
            value={idInput}
            onChange={(event) => {
              setIdInput(event.target.value)
              setCreateError('')
            }}
          />
        </div>
        <div className="space-y-1">
          <Label htmlFor="admin-account-rule">{t('admin.accountRule')}</Label>
          <select
            id="admin-account-rule"
            className={SELECT_CLASS}
            value={ruleInput}
            onChange={(event) => {
              setRuleInput(event.target.value as AdminAccountRule)
              setCreateError('')
            }}
          >
            {RULE_VALUES.map((rule) => (
              <option key={rule} value={rule}>
                {t(RULE_LABEL_KEYS[rule])}
              </option>
            ))}
          </select>
        </div>
        {createError ? (
          <p role="alert" className="text-[11px] text-destructive">
            {createError}
          </p>
        ) : null}
        <Button
          size="sm"
          data-testid="admin-account-create"
          disabled={!idInput.trim() || createAccount.isPending}
          onClick={() => {
            setCreateError('')
            createAccount.mutate()
          }}
        >
          {createAccount.isPending ? t('common.loading') : t('admin.accountAdd')}
        </Button>
      </div>

      {editAccount ? (
        <Sheet
          open
          onClose={() => {
            setEditAccount(null)
            setEditError('')
          }}
          canClose={!updateAccount.isPending}
          title={t('admin.accountEdit')}
          footer={
            <div className="flex gap-2">
              <Button
                variant="outline"
                className="flex-1"
                disabled={updateAccount.isPending}
                onClick={() => {
                  setEditAccount(null)
                  setEditError('')
                }}
              >
                {t('common.cancel')}
              </Button>
              <Button
                className="flex-1"
                data-testid="admin-account-save-rule"
                disabled={updateAccount.isPending}
                onClick={() => updateAccount.mutate({ account: editAccount, rule: editRule })}
              >
                {updateAccount.isPending ? t('common.loading') : t('admin.accountSaveRole')}
              </Button>
            </div>
          }
        >
          <div className="space-y-3">
            <p dir="ltr" className="text-start font-mono text-xs text-muted-foreground">
              {editAccount.id_admin}
            </p>
            <div className="space-y-1">
              <Label htmlFor="admin-account-edit-rule">{t('admin.accountRule')}</Label>
              <select
                id="admin-account-edit-rule"
                className={SELECT_CLASS}
                value={editRule}
                onChange={(event) => {
                  setEditRule(event.target.value as AdminAccountRule)
                  setEditError('')
                }}
              >
                {RULE_VALUES.map((rule) => (
                  <option key={rule} value={rule}>
                    {t(RULE_LABEL_KEYS[rule])}
                  </option>
                ))}
              </select>
            </div>
            {editError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {editError}
              </p>
            ) : null}
          </div>
        </Sheet>
      ) : null}

      {deleteConfirm ? (
        <ConfirmSheet
          title={t('admin.accountDeleteTitle')}
          description={deleteError || t('admin.accountDeleteDesc')}
          confirmLabel={t('common.delete')}
          pending={deleteAccount.isPending}
          destructive
          onConfirm={() => deleteAccount.mutate(deleteConfirm)}
          onClose={() => {
            setDeleteConfirm(null)
            setDeleteError('')
          }}
        />
      ) : null}
    </section>
  )
}
