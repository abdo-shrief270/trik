/** Pure helpers for the support views (#515): audit targets and details, a user's security changes. Tested in tests/unit. */
import { hasPermission, intlLocale } from './admin'

/** "14 Dec 2026, 14:30", Cairo time, Western digits: the same shape as the workspace timeline. */
export function dateTime(iso: string | null | undefined, locale: string): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  return new Intl.DateTimeFormat(intlLocale(locale), { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Africa/Cairo' }).format(d)
}

export interface AuditDataSummary { from?: string; to?: string; identity_checks?: string; role?: string; status?: string }

export type SummaryPart =
  | { kind: 'change'; from: string; to: string }
  | { kind: 'from' | 'to' | 'role' | 'status'; value: string }
  | { kind: 'checks'; checks: string[] }

const text = (v: unknown): string => (typeof v === 'string' ? v.trim() : '')

/**
 * The API's allow-listed `data_summary` as parts the page labels (an `audit.detail.*` key each), in a fixed order.
 * Only the keys we know, only strings: the page prints them as text, never as HTML.
 */
export function summaryParts(summary: AuditDataSummary | null | undefined): SummaryPart[] {
  if (!summary || typeof summary !== 'object') return []
  const parts: SummaryPart[] = []
  const from = text(summary.from)
  const to = text(summary.to)
  if (from && to) parts.push({ kind: 'change', from, to })
  else if (from) parts.push({ kind: 'from', value: from })
  else if (to) parts.push({ kind: 'to', value: to })
  const checks = text(summary.identity_checks).split(',').map((c) => c.trim()).filter(Boolean)
  if (checks.length) parts.push({ kind: 'checks', checks })
  const role = text(summary.role)
  if (role) parts.push({ kind: 'role', value: role })
  const status = text(summary.status)
  if (status) parts.push({ kind: 'status', value: status })
  return parts
}

/** The identity checks we have our own words for (`audit.checks.*`); any other is shown as the API wrote it. */
export const KNOWN_CHECKS = ['email_code', 'whatsapp_code'] as const

export function checkLabelKey(check: string): string | null {
  return (KNOWN_CHECKS as readonly string[]).includes(check) ? `audit.checks.${check}` : null
}

/** The targets with a page of their own. */
const TARGET_PAGES: Record<string, { path: string; permission: string }> = {
  user: { path: '/users', permission: 'platform.users.view' },
  workspace: { path: '/workspaces', permission: 'platform.workspaces.view' },
  feature: { path: '/features', permission: 'platform.workspaces.view' },
}

/** The kinds of target the log can be filtered by, and that have a name on screen. */
export const TARGET_TYPES = ['workspace', 'user', 'feature', 'coupon', 'announcement', 'status_incident', 'workspace_deletion', 'whatsapp_number', 'lab_environment'] as const

export function targetTypeKey(type: string | null | undefined): string | null {
  return type && (TARGET_TYPES as readonly string[]).includes(type) ? `audit.targets.${type}` : null
}

/** An id short enough for a table cell: "0193a7c2…" (the full id is in the title and the link). */
export function shortId(id: string): string {
  return id.length > 10 ? `${id.slice(0, 8)}…` : id
}

/** Where an audit row's target lives in HQ, or null: an unknown type, no id, or a page this staff member can't open. */
export function auditTargetLink(target: { type?: string; id?: string } | null | undefined, permissions: readonly string[] | undefined): string | null {
  const page = target?.type ? TARGET_PAGES[target.type] : undefined
  if (!page || !target?.id || !hasPermission(permissions, page.permission)) return null
  return `${page.path}/${encodeURIComponent(target.id)}`
}

export interface AuditFilters { action: string; targetType: string; targetId: string; staff: string; workspace: string; days: string; stepUp: boolean; everything: boolean }

/** The periods the log can be read back over; '' is everything. */
export const AUDIT_DAYS = ['1', '7', '30', '90'] as const

const one = (v: unknown): string => text(Array.isArray(v) ? v[0] : v)

/** The audit filters as the URL carries them (`?target_type=user&target_id=…&action=…`). */
export function auditFiltersFromQuery(query: Record<string, unknown>): AuditFilters {
  return { action: one(query.action).slice(0, 80), targetType: one(query.target_type).slice(0, 40), targetId: one(query.target_id).slice(0, 64),
    staff: one(query.staff_user_id).slice(0, 64), workspace: one(query.workspace_id).slice(0, 64), days: (AUDIT_DAYS as readonly string[]).includes(one(query.days)) ? one(query.days) : '', stepUp: one(query.step_up) === '1', everything: one(query.requests) === '1' }
}

/** The same filters back as the page's own query: only the ones set. */
export function auditQuery(f: Partial<AuditFilters>): Record<string, string> {
  const set: [string, string][] = [['action', text(f.action)], ['target_type', text(f.targetType)], ['target_id', text(f.targetId)], ['staff_user_id', text(f.staff)], ['workspace_id', text(f.workspace)], ['days', text(f.days)], ['step_up', f.stepUp ? '1' : ''], ['requests', f.everything ? '1' : '']]
  return Object.fromEntries(set.filter(([, v]) => v))
}

/** The filters as the API takes them. Plain page views (`request` rows) are left out unless asked for. */
export function auditParams(f: AuditFilters, now: Date = new Date()): { action?: string; target_type?: string; target_id?: string; staff_user_id?: string; workspace_id?: string; step_up?: boolean; actions_only?: boolean; from?: string } {
  return {
    ...(f.action ? { action: f.action } : {}), ...(f.targetType ? { target_type: f.targetType } : {}), ...(f.targetId ? { target_id: f.targetId } : {}),
    ...(f.staff ? { staff_user_id: f.staff } : {}), ...(f.workspace ? { workspace_id: f.workspace } : {}),
    ...(f.stepUp ? { step_up: true } : {}), ...(f.everything ? {} : { actions_only: true }),
    ...(f.days ? { from: new Date(now.getTime() - Number(f.days) * 86_400_000).toISOString() } : {}),
  }
}

/** A network as HQ shows it: the first two parts of an address, never the whole of it. */
export function networkOf(ip: unknown): string | null {
  if (typeof ip !== 'string' || !ip) return null
  const v4 = /^(\d{1,3})\.(\d{1,3})\./.exec(ip)
  if (v4) return `${v4[1]}.${v4[2]}.*.*`
  const v6 = ip.split(':')
  return v6.length > 2 ? `${v6[0]}:${v6[1] || '0'}:*` : null
}

/** The security changes the user endpoint lists (`secActions.*` keys are the action without its `user.` prefix). */
export const SECURITY_ACTIONS = ['user.password_reset', 'user.email_changed', 'user.two_factor_reset', 'user.sessions_revoked', 'user.suspended', 'user.reactivated', 'user.verification_resent'] as const
export type SecurityAction = (typeof SECURITY_ACTIONS)[number]

/** The i18n key for a security action, or null for one we have no words for (shown as the API wrote it). */
export function securityActionKey(action: string): string | null {
  return (SECURITY_ACTIONS as readonly string[]).includes(action) ? `secActions.${action.slice('user.'.length)}` : null
}

export interface SecurityChange { key: 'passwordReset' | 'emailChange' | 'twoFactorReset'; action: SecurityAction; at: string | null }

/** The three "last …" lines of a user's Recent security changes block; `at` null means none recorded. */
export function securityChanges(user: { password_reset_at?: string | null; email_changed_at?: string | null; two_factor_reset_at?: string | null }): SecurityChange[] {
  return [
    { key: 'passwordReset', action: 'user.password_reset', at: user.password_reset_at ?? null },
    { key: 'emailChange', action: 'user.email_changed', at: user.email_changed_at ?? null },
    { key: 'twoFactorReset', action: 'user.two_factor_reset', at: user.two_factor_reset_at ?? null },
  ]
}

/**
 * How a staff member reaches the rows behind the block: the filtered audit log (`platform.audit.view`), else the
 * user's own security rows inline (`platform.users.audit`: Support has this one and not the log), else the dates only.
 */
export function securityHistoryMode(permissions: readonly string[] | undefined): 'audit' | 'inline' | 'none' {
  if (hasPermission(permissions, 'platform.audit.view')) return 'audit'
  return hasPermission(permissions, 'platform.users.audit') ? 'inline' : 'none'
}

/** The audit log filtered to one user (and one action): a link only for those who may open the log, else null. */
export function securityAuditLink(userId: string, action: string | null, permissions: readonly string[] | undefined): { path: '/audit'; query: { target_type: 'user'; target_id: string; action?: string } } | null {
  if (securityHistoryMode(permissions) !== 'audit' || !userId) return null
  return { path: '/audit', query: { target_type: 'user', target_id: userId, ...(action ? { action } : {}) } }
}
