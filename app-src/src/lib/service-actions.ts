import { ApiError, action, type ActionOptions } from './api'
import type {
  ChangeLinkResult,
  DeleteExpiredResult,
  EditNoteResult,
  ReportIssueResult,
  ServiceToggleResult,
  TestAccountResult,
} from './types'

/**
 * Service-management requests. Every value coming from a route, the panel or
 * a form is coerced to a bounded scalar before it is sent - the PHP handlers
 * read scalars only (`mini_scalar_str`, explicit casts), so arrays/objects or
 * oversized strings must never reach them.
 */

const MAX_USERNAME = 64
const MAX_NOTE = 300
const MAX_REPORT = 2000

export function guardUsername(value: unknown): string {
  if (typeof value !== 'string') return ''
  return value.trim().slice(0, MAX_USERNAME)
}

export function guardNote(value: unknown): string {
  if (typeof value !== 'string') return ''
  return value.trim().slice(0, MAX_NOTE)
}

export function guardReportText(value: unknown): string {
  if (typeof value !== 'string') return ''
  return value.trim().slice(0, MAX_REPORT)
}

function requireUsername(username: unknown): string {
  const clean = guardUsername(username)
  if (!clean) throw new ApiError('Invalid service username.', 0, 'invalid')
  return clean
}

export async function toggleService(
  username: unknown,
  active: boolean,
): Promise<ServiceToggleResult> {
  const clean = requireUsername(username)
  const response = await action<ServiceToggleResult>(
    'service_toggle',
    { username: clean, active: active ? 'true' : 'false' },
    { method: 'POST' },
  )
  return response.obj
}

export async function editServiceNote(
  username: unknown,
  note: unknown,
): Promise<EditNoteResult> {
  const clean = requireUsername(username)
  const response = await action<EditNoteResult>(
    'edit_note',
    { username: clean, note: guardNote(note) },
    { method: 'POST' },
  )
  return response.obj
}

export async function rotateSubscriptionLink(username: unknown): Promise<ChangeLinkResult> {
  const clean = requireUsername(username)
  const response = await action<ChangeLinkResult>(
    'change_link',
    { username: clean },
    { method: 'POST' },
  )
  return response.obj
}

export async function deleteExpiredService(username: unknown): Promise<DeleteExpiredResult> {
  const clean = requireUsername(username)
  const response = await action<DeleteExpiredResult>(
    'delete_expired',
    { username: clean },
    { method: 'POST' },
  )
  return response.obj
}

export async function reportServiceIssue(
  username: unknown,
  text: unknown,
): Promise<ReportIssueResult> {
  const clean = requireUsername(username)
  const message = guardReportText(text)
  if (!message) throw new ApiError('Report text is required.', 0, 'invalid')
  const response = await action<ReportIssueResult>(
    'report_issue',
    { username: clean, text: message },
    { method: 'POST' },
  )
  return response.obj
}

/** Free trial account; the only service action with server idempotency. */
export async function createTestAccount(idempotencyKey: string): Promise<TestAccountResult> {
  const options: ActionOptions = { method: 'POST', idempotencyKey }
  const response = await action<TestAccountResult>('usertest', {}, options)
  return response.obj
}
