/**
 * The workspace audit log screen (#87): the filter list built from GET /workspace/audit/actions, the query sent to
 * GET /workspace/audit, and how a row reads. Pure, tested in tests/unit/audit.spec.ts.
 */
import { dayBounds } from '../../ui/utils/format'

export interface AuditActionInfo { action: string; group: string; label: { ar: string; en: string } }
export interface AuditFilters { actor: string; action: string; from: string; to: string }

export const NO_FILTERS: AuditFilters = { actor: '', action: '', from: '', to: '' }

const pick = (text: { ar: string; en: string }, locale: string) => (locale === 'ar' ? text.ar || text.en : text.en || text.ar)

/** A row's action in the reader's language; an action the list does not know yet shows as it is stored. */
export function actionLabel(action: string, actions: readonly AuditActionInfo[], locale: string): string {
  const hit = actions.find((a) => a.action === action)
  return hit ? pick(hit.label, locale) : action
}

/**
 * The "What happened" filter: each group first as a whole ("Team: everything", sent as `member.*`), then its
 * actions. A group with one action is listed as that action only.
 */
export function actionOptions(
  actions: readonly AuditActionInfo[],
  locale: string,
  text: { groupName: (group: string) => string; wholeGroup: (name: string) => string; inGroup: (name: string, label: string) => string },
): { value: string; label: string }[] {
  const groups = [...new Set(actions.map((a) => a.group))]
  return groups.flatMap((group) => {
    const own = actions.filter((a) => a.group === group)
    const name = text.groupName(group)
    const rows = own.map((a) => ({ value: a.action, label: text.inGroup(name, pick(a.label, locale)) }))
    return own.length > 1 ? [{ value: `${group}.*`, label: text.wholeGroup(name) }, ...rows] : rows
  })
}

/** Only values the API accepts go out (its pattern for `action`, a uuid for `actor`). */
const ACTION = /^[a-z_]+(\.[a-z_]+|\.\*)$/
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

/**
 * The query for GET /workspace/audit. Dates are whole days **in the workspace's time zone**: `from` is the first
 * instant of its day and `to` the last one, so "to 14 Dec" includes everything that happened on the 14th there.
 */
export function auditQuery(filters: AuditFilters, timeZone: string): { actor?: string; action?: string; from?: string; to?: string } {
  const q: { actor?: string; action?: string; from?: string; to?: string } = {}
  if (UUID.test(filters.actor)) q.actor = filters.actor
  if (ACTION.test(filters.action) && filters.action.length <= 60) q.action = filters.action
  const from = dayBounds(filters.from, timeZone)
  const to = dayBounds(filters.to, timeZone)
  if (from) q.from = from.from
  if (to) q.to = to.to
  return q
}

/** The end is before the start: the API would refuse it (422), so the screen says so first. */
export function datesReversed(filters: Pick<AuditFilters, 'from' | 'to'>): boolean {
  return !!filters.from && !!filters.to && filters.to < filters.from
}

export function filterCount(filters: AuditFilters): number {
  return [filters.actor, filters.action, filters.from, filters.to].filter(Boolean).length
}

/**
 * The detail under a row, from the event's `data`: a role change ({ from, to }), the invited email, or how many
 * orders a bulk action reached ({ requested, succeeded }). Anything else stays out (the data is free-form: never
 * print it raw).
 */
export type AuditDetail = { kind: 'roles'; from: string; to: string } | { kind: 'email'; email: string } | { kind: 'bulk'; done: number; total: number }

export function auditDetail(data: unknown): AuditDetail | null {
  if (!data || typeof data !== 'object') return null
  const d = data as Record<string, unknown>
  if (typeof d.from === 'string' && typeof d.to === 'string') return { kind: 'roles', from: d.from, to: d.to }
  if (typeof d.email === 'string' && d.email) return { kind: 'email', email: d.email }
  if (typeof d.succeeded === 'number' && typeof d.requested === 'number') return { kind: 'bulk', done: d.succeeded, total: d.requested }
  return null
}

/**
 * Rows → a CSV file Excel opens in Arabic (a byte-order mark, CRLF). A cell that starts like a formula is kept as text
 * (a leading apostrophe): names in the log are typed by people.
 */
export function csvFile(rows: readonly (readonly string[])[]): string {
  const cell = (v: string) => {
    const safe = /^[=+\-@\t\r]/.test(v) ? `'${v}` : v
    return /[",\r\n]/.test(safe) ? `"${safe.replace(/"/g, '""')}"` : safe
  }
  return `\uFEFF${rows.map((r) => r.map(cell).join(',')).join('\r\n')}\r\n`
}
