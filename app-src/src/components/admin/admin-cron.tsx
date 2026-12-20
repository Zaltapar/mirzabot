import { useMutation, useQueryClient } from '@tanstack/react-query'
import { RefreshCw, Timer, Wrench } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import {
  CRON_TIME_FIELDS,
  adminCronFix,
  adminCronTimesSet,
  type CronTimeField,
} from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { formatDuration, parseIntegerInput } from '../../lib/format'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { queryKeys, useAdminCronStatus } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { Switch } from '../ui/switch'
import { ErrorState, ListSkeleton } from '../ui/state'

const EMPTY_TIMES: Record<CronTimeField, string> = {
  cronvolumere: '',
  on_hold_day: '',
  removedayc: '',
  volumewarn: '',
  balance_value_alert: '',
}

/**
 * System tab: cron dispatcher state, the job list and the five scheduled-time
 * settings. The server DTO never carries a job error string or a secret, so
 * the card only ever renders titles, schedules and state badges; the raw
 * command is shown in a <pre> exactly as returned, and nothing else from it.
 * Fix is convergent, so it refreshes the cached status with its response;
 * times save merges the returned times into the cached status.
 */
export function AdminCron() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const status = useAdminCronStatus(true)
  const [times, setTimes] = useState<Record<CronTimeField, string>>({ ...EMPTY_TIMES })
  const [timesError, setTimesError] = useState('')
  const [normalTime, setNormalTime] = useState(false)

  const serverTimes = status.data?.times
  useEffect(() => {
    if (!serverTimes) return
    setTimes({
      cronvolumere: String(serverTimes.cronvolumere),
      on_hold_day: String(serverTimes.on_hold_day),
      removedayc: String(serverTimes.removedayc),
      volumewarn: String(serverTimes.volumewarn),
      balance_value_alert: String(serverTimes.balance_value_alert),
    })
  }, [serverTimes])

  const fix = useMutation({
    mutationFn: adminCronFix,
    onSuccess: (result) => {
      queryClient.setQueryData(queryKeys.adminCronStatus(), result)
      haptic.notification('success')
      toast.success(t('admin.cronFixDone'))
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(apiErrorMessage(error, t))
    },
  })

  const save = useMutation({
    mutationFn: adminCronTimesSet,
    onSuccess: (result) => {
      queryClient.setQueryData(queryKeys.adminCronStatus(), (old) => old ? { ...old, times: result } : old)
      setTimesError('')
      haptic.notification('success')
      toast.success(t('admin.cronTimesSaved'))
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setTimesError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const saveTimes = () => {
    const payload: Partial<Record<CronTimeField, number>> = {}
    for (const field of CRON_TIME_FIELDS) {
      const parsed = parseIntegerInput(times[field])
      if (parsed === null) {
        setTimesError(t('admin.cronTimesInvalid'))
        return
      }
      payload[field] = parsed
    }
    save.mutate(payload)
  }

  const agoText = (agoSeconds: number | null | undefined): string => {
    if (agoSeconds === null || agoSeconds === undefined) return t('admin.cronNever')
    if (normalTime) return formatDuration(agoSeconds)
    return agoSeconds < 60
      ? t('admin.cronJustNow')
      : `${Math.floor(agoSeconds / 60)} ${t('admin.cronMinutesAgo')}`
  }

  return (
    <section className="space-y-3" data-testid="admin-cron">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Timer className="size-4 text-brand" aria-hidden />
        {t('admin.cronTitle')}
      </h2>
      <p className="text-xs text-muted-foreground">{t('admin.cronDesc')}</p>

      {status.isPending ? (
        <ListSkeleton rows={2} />
      ) : status.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(status.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void status.refetch()}
        />
      ) : status.data ? (
        <div className="space-y-3">
          <div
            data-testid="admin-cron-dispatcher"
            className="space-y-1 rounded-2xl border border-border bg-card p-3 shadow-sm"
          >
            <p className="text-sm font-medium">
              {status.data.dispatcher.running
                ? t('admin.cronDispatcherRunning')
                : t('admin.cronDispatcherStopped')}
            </p>
            <div className="flex items-center justify-between gap-2">
              <p data-testid="admin-cron-dispatcher-ago" className="text-xs text-muted-foreground">
                {t('admin.cronLastRun')} {agoText(status.data.dispatcher.ago_seconds)}
              </p>
              <div data-testid="admin-cron-time-view" className="flex items-center gap-2">
                <span className="text-[11px] text-muted-foreground">{t('admin.cronNormalTimeView')}</span>
                <Switch
                  checked={normalTime}
                  onCheckedChange={setNormalTime}
                  label={t('admin.cronNormalTimeView')}
                />
              </div>
            </div>
            {status.data.runtime.pdo_mysql === false ? (
              <p className="text-xs text-amber-600">
                {t('admin.cronPdoMissing')}
                {status.data.runtime.php_cli ? ` (${status.data.runtime.php_cli})` : ''}
              </p>
            ) : null}
          </div>

          {status.data.command !== null ? (
            <div className="space-y-1">
              <p className="text-xs font-medium text-muted-foreground">{t('admin.cronCommand')}</p>
              <pre
                data-testid="admin-cron-command"
                dir="ltr"
                className="overflow-x-auto rounded-xl border border-border bg-muted p-2 text-[11px]"
              >
                {status.data.command}
              </pre>
            </div>
          ) : null}

          <Button data-testid="admin-cron-fix" disabled={fix.isPending} onClick={() => fix.mutate()}>
            <Wrench className="size-4" aria-hidden />
            {fix.isPending ? t('admin.cronFixing') : t('admin.cronFix')}
          </Button>

          <div data-testid="admin-cron-jobs" className="space-y-2">
            <p className="text-sm font-medium">{t('admin.cronJobsTitle')}</p>
            <ul className="space-y-2">
              {status.data.jobs.map((job) => (
                <li
                  key={job.job}
                  data-testid={`admin-cron-job-${job.job}`}
                  className="space-y-1 rounded-2xl border border-border bg-card p-3 shadow-sm"
                >
                  <div className="flex items-center justify-between gap-2">
                    <p className="text-sm font-medium">{job.title}</p>
                    <span className="shrink-0 text-xs text-muted-foreground">
                      {job.failed
                        ? t('admin.cronState.error')
                        : t(`admin.cronState.${job.state}` as TranslationKey)}
                    </span>
                  </div>
                  <p dir="ltr" className="truncate font-mono text-[11px] text-muted-foreground">
                    {job.schedule}
                  </p>
                  <p
                    data-testid={`admin-cron-job-ago-${job.job}`}
                    className="text-xs text-muted-foreground"
                  >
                    {t('admin.cronLastRun')} {agoText(job.ago_seconds)}
                  </p>
                </li>
              ))}
            </ul>
          </div>

          <div data-testid="admin-cron-times" className="space-y-2">
            <p className="text-sm font-medium">{t('admin.cronTimesTitle')}</p>
            <p className="text-xs text-muted-foreground">{t('admin.cronTimesDesc')}</p>
            {CRON_TIME_FIELDS.map((field) => (
              <div key={field} className="space-y-1">
                <Label htmlFor={`admin-cron-time-${field}`}>
                  {t(`admin.cronTime.${field}` as TranslationKey)}
                </Label>
                <Input
                  id={`admin-cron-time-${field}`}
                  inputMode="numeric"
                  autoComplete="off"
                  data-testid={`admin-cron-time-${field}`}
                  value={times[field]}
                  onChange={(event) => {
                    setTimes((current) => ({ ...current, [field]: event.target.value }))
                    setTimesError('')
                  }}
                />
              </div>
            ))}
            <Button
              data-testid="admin-cron-times-save"
              disabled={save.isPending}
              onClick={saveTimes}
            >
              <RefreshCw className="size-4" aria-hidden />
              {save.isPending ? t('admin.cronTimesSaving') : t('admin.cronTimesSave')}
            </Button>
            {timesError !== '' ? (
              <p data-testid="admin-cron-error" className="text-sm text-red-600">
                {timesError}
              </p>
            ) : null}
          </div>
        </div>
      ) : null}
    </section>
  )
}
