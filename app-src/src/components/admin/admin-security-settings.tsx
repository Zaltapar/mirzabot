import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ShieldCheck } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminAdvancedSettingsSet } from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n } from '../../lib/i18n'
import { queryKeys, useAdminAdvancedSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label, Textarea } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

/**
 * Security settings card: replace the administrator password (current + new,
 * never prefilled and never echoed back) and edit the panel allowed-IP list.
 * A lock-out rejection is rendered inline with the caller's current IP.
 */
export function AdminSecuritySettings() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const settings = useAdminAdvancedSettings(true)

  const [currentPassword, setCurrentPassword] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [passwordError, setPasswordError] = useState('')
  const [allowedIps, setAllowedIps] = useState('')
  const [ipsError, setIpsError] = useState('')

  // Seed from the primitive so a background refetch with an unchanged server
  // value never overwrites edits in progress (same pattern as the other cards).
  const serverAllowedIps = settings.data?.security.allowed_ips
  useEffect(() => {
    if (serverAllowedIps === undefined) return
    setAllowedIps(serverAllowedIps)
  }, [serverAllowedIps])

  const passwordSave = useMutation({
    mutationFn: (fields: { current_password: string; new_password: string }) =>
      adminAdvancedSettingsSet('security_password', fields),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.passwordChanged'))
      setCurrentPassword('')
      setNewPassword('')
      setConfirmPassword('')
      setPasswordError('')
      void queryClient.invalidateQueries({ queryKey: queryKeys.adminAdvancedSettings })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setPasswordError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const ipsSave = useMutation({
    mutationFn: (value: string) =>
      adminAdvancedSettingsSet('security_ips', { allowed_ips: value }),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.advancedSaved'))
      setIpsError('')
      void queryClient.invalidateQueries({ queryKey: queryKeys.adminAdvancedSettings })
    },
    onError: (error) => {
      haptic.notification('error')
      if (error instanceof ApiError && error.status === 422 && error.message === 'would_lock_out') {
        const ip = (error.payload as { obj?: { current_ip?: string } }).obj?.current_ip ?? ''
        setIpsError(t('admin.allowedIpsLockOut', { ip }))
        return
      }
      const message = apiErrorMessage(error, t)
      setIpsError(message)
      toast.error(message)
    },
  })

  const submitPassword = () => {
    if (newPassword !== confirmPassword) {
      toast.error(t('admin.passwordMismatch'))
      return
    }
    if (!currentPassword || !newPassword) return
    setPasswordError('')
    passwordSave.mutate({
      current_password: currentPassword,
      new_password: newPassword,
    })
  }

  const submitIps = () => {
    setIpsError('')
    ipsSave.mutate(allowedIps)
  }

  return (
    <section className="space-y-3" data-testid="admin-security-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <ShieldCheck className="size-4 text-brand" aria-hidden />
        {t('admin.securityTitle')}
        <HelpMark
          label={t('help.settings.security.title')}
          title={t('help.settings.security.title')}
        >
          {t('help.settings.security.body')}
        </HelpMark>
      </h2>

      {settings.isPending ? (
        <ListSkeleton rows={3} />
      ) : settings.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(settings.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void settings.refetch()}
        />
      ) : (
        <div className="space-y-4 rounded-2xl border border-border bg-card p-3 shadow-sm">
          <div className="space-y-2">
            <h3 className="text-xs font-semibold">{t('admin.adminPasswordTitle')}</h3>
            <div className="space-y-1">
              <Label htmlFor="admin-security-current-password">{t('admin.currentPassword')}</Label>
              <Input
                id="admin-security-current-password"
                type="password"
                dir="ltr"
                autoComplete="new-password"
                value={currentPassword}
                onChange={(event) => {
                  setCurrentPassword(event.target.value)
                  setPasswordError('')
                }}
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-security-new-password">{t('admin.newPassword')}</Label>
              <Input
                id="admin-security-new-password"
                type="password"
                dir="ltr"
                autoComplete="new-password"
                value={newPassword}
                onChange={(event) => {
                  setNewPassword(event.target.value)
                  setPasswordError('')
                }}
              />
            </div>
            <div className="space-y-1">
              <Label htmlFor="admin-security-confirm-password">
                {t('admin.confirmNewPassword')}
              </Label>
              <Input
                id="admin-security-confirm-password"
                type="password"
                dir="ltr"
                autoComplete="new-password"
                value={confirmPassword}
                onChange={(event) => {
                  setConfirmPassword(event.target.value)
                  setPasswordError('')
                }}
              />
            </div>

            {passwordError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {passwordError}
              </p>
            ) : null}

            <Button
              size="sm"
              data-testid="admin-security-password-save"
              disabled={passwordSave.isPending}
              onClick={submitPassword}
            >
              {passwordSave.isPending ? t('common.loading') : t('admin.advancedSave')}
            </Button>
          </div>

          <div className="space-y-2 border-t border-border pt-3">
            <div className="space-y-1">
              <Label htmlFor="admin-security-allowed-ips">{t('admin.allowedIps')}</Label>
              <Textarea
                id="admin-security-allowed-ips"
                dir="ltr"
                autoComplete="off"
                value={allowedIps}
                onChange={(event) => {
                  setAllowedIps(event.target.value)
                  setIpsError('')
                }}
              />
              <p className="text-[11px] text-muted-foreground">{t('admin.allowedIpsHint')}</p>
            </div>

            {ipsError ? (
              <p role="alert" className="text-[11px] text-destructive">
                {ipsError}
              </p>
            ) : null}

            <Button
              size="sm"
              data-testid="admin-security-ips-save"
              disabled={ipsSave.isPending}
              onClick={submitIps}
            >
              {ipsSave.isPending ? t('common.loading') : t('admin.advancedSave')}
            </Button>
          </div>
        </div>
      )}
    </section>
  )
}
