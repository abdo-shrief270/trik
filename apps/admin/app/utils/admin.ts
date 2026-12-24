/** Pure helpers for the admin app (tested in tests/unit). */
import type { components } from '../types/api'
import { intlLocale, relativeTime } from '../../../web/layers/ui/utils/format'
import { addDays, cairoDay } from './time'

export interface ApiProblem {
  status: number
  code: string
  detail?: string
  errors?: Record<string, string[]>
  /** Why, where one code has several causes (`coupon-invalid`). */
  reason?: string
  /** `feature-needs`: the features that are in the way, and for how many workspaces. */
  needs?: { feature: string; workspaces: number }[]
  /** `feature-changed`: which feature, and how it is now. Read it with `featureNow()`. */
  feature?: string
  current?: unknown
}

export class ApiError extends Error {
  readonly problem: ApiProblem

  constructor(problem: ApiProblem) {
    super(problem.detail ?? problem.code)
    this.name = 'ApiError'
    this.problem = problem
  }

  get status() {
    return this.problem.status
  }

  get code() {
    return this.problem.code
  }
}

/** Any failed response body as a problem (problem+json from the API, anything else from a proxy). */
export function toProblem(status: number, body: unknown): ApiProblem {
  if (body && typeof body === 'object' && typeof (body as { code?: unknown }).code === 'string') {
    const b = body as { code: string; detail?: unknown; errors?: unknown; reason?: unknown; needs?: unknown; feature?: unknown; current?: unknown }
    return {
      status,
      code: b.code,
      detail: typeof b.detail === 'string' ? b.detail : undefined,
      errors: b.errors && typeof b.errors === 'object' ? (b.errors as Record<string, string[]>) : undefined,
      reason: typeof b.reason === 'string' ? b.reason : undefined,
      ...(typeof b.feature === 'string' ? { feature: b.feature } : {}),
      ...(b.current && typeof b.current === 'object' ? { current: b.current } : {}),
      ...(Array.isArray(b.needs) ? { needs: b.needs as ApiProblem['needs'] } : {}),
    }
  }
  return { status, code: status === 0 ? 'network' : status === 404 ? 'not-found' : status >= 500 ? 'server-error' : 'generic' }
}

/** The i18n key for a failed-jobs list problem the table shows inline (not as a generic error), or null. */
export function failedJobsProblemKey(e: unknown): string | null {
  const code = e instanceof ApiError ? e.code : (e as { code?: unknown } | null)?.code
  return code === 'failed-jobs-filter-timeout' ? 'health.jobs.filterTimeout' : null
}

/** Problems of a user action said in our own words (ar and en), not the API's English detail: the i18n key, or null. */
const USER_ACTION_PROBLEMS: Record<string, string> = {
  'resend-throttled': 'actions.user.resendThrottled',
  'own-account': 'actions.ownAccount',
  'staff-account': 'actions.staffAccount',
}

/** Resends of a verification email per account per hour (AccountActions::RESEND_PER_HOUR in the API; the 429 says it in its detail). */
export const RESEND_PER_HOUR = 3

export function userActionProblemKey(e: unknown): string | null {
  const code = e instanceof ApiError ? e.code : (e as { code?: unknown } | null)?.code
  return typeof code === 'string' ? USER_ACTION_PROBLEMS[code] ?? null : null
}

/** What to do with a failed admin request. */
export function failureKind(p: ApiProblem): 'signed-out' | 'step-up' | 'other' {
  // a plain 404 on /admin/* means "not staff, or no longer": the admin API hides itself. A 404 with its own code
  // (unknown-limit-key, store-not-found) is a real answer from a signed-in session: not a reason to sign out.
  if (p.code === 'admin-session-expired' || (p.status === 404 && p.code === 'not-found') || p.status === 401) return p.code === 'step-up-required' ? 'step-up' : 'signed-out'
  return 'other'
}

/** Does the staff member have this platform permission? (The API checks again on every request.) */
export function hasPermission(permissions: readonly string[] | undefined, permission: string): boolean {
  return !!permissions?.includes(permission)
}

/** One line for an audit event, e.g. "GET /v1/admin/audit · 200". */
export function auditSummary(e: { action: string; request?: Record<string, unknown>; data?: Record<string, unknown> }): string {
  if (e.action !== 'request') return e.action
  const method = typeof e.request?.method === 'string' ? e.request.method : ''
  const path = typeof e.request?.path === 'string' ? e.request.path : ''
  const status = e.data?.status
  return [method && path ? `${method} ${path}` : 'request', status !== undefined ? String(status) : ''].filter(Boolean).join(' · ')
}

/** System Lab (ADR 0014): a run's status as a badge tone. Never lime: that is only for a confirmed order. */
export function labTone(status: string): 'success' | 'danger' | 'warning' | 'neutral' {
  return status === 'passed' ? 'success' : status === 'failed' ? 'danger' : status === 'sent' || status === 'queued' ? 'warning' : 'neutral'
}

/** A run is still moving while queued or sent: keep polling it. */
export function labRunning(status: string): boolean {
  return status === 'queued' || status === 'sent'
}

/** Scenarios grouped by source, in a fixed order: WhatsApp, Shopify, EasyOrders. */
export function groupScenarios<T extends { source: string }>(scenarios: readonly T[]): { source: string; items: T[] }[] {
  const order = ['whatsapp', 'shopify', 'easyorders']
  const rank = (source: string) => (order.includes(source) ? order.indexOf(source) : order.length) // unknown sources last
  const sources = [...new Set(scenarios.map((s) => s.source))].sort((a, b) => rank(a) - rank(b))
  return sources.map((source) => ({ source, items: scenarios.filter((s) => s.source === source) }))
}

/** Is a nav item the current page? Its own path, or a page below it (not for "/", which would match everything). */
export function navActive(path: string, to: string): boolean {
  return to === '/' ? path === '/' : path === to || path.startsWith(`${to}/`)
}

/**
 * The Intl locale (Arabic keeps Western digits, the brand book) and "12 min ago" come from the shared kit, so HQ and
 * the seller app format alike. Every Intl formatter in HQ goes through intlLocale(): a plain Arabic locale would print
 * Arabic-Indic digits. Re-exported here because HQ's utils and tests import them from this file.
 */
export { intlLocale, relativeTime }

/** "14:30", Cairo time, Western digits: a moment staff will compare with the clock (it doesn't tick like "in 40 minutes"). */
export function clockTime(iso: string, locale: string): string {
  return new Intl.DateTimeFormat(intlLocale(locale), { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'Africa/Cairo' }).format(new Date(iso))
}

/** How a timeline event is shown: problems in red, staff actions in indigo, the rest plain. */
export function timelineTone(kind: string): 'danger' | 'staff' | 'plain' {
  if (kind.endsWith('.failed') || kind === 'store.problems' || kind === 'number.disconnected' || kind === 'store.uninstalled') return 'danger'
  return kind.startsWith('staff.') ? 'staff' : 'plain'
}

/** One short line from an event's detail: counts, codes, numbers, reasons. Never more than it carries. */
export function timelineDetail(kind: string, d: Record<string, unknown>): string {
  const parts: string[] = []
  if (typeof d.count === 'number') parts.push(`×${d.count}`)
  for (const key of ['code', 'outcome', 'provider', 'display_phone_number', 'platform', 'shop_domain', 'source', 'status']) {
    const v = d[key]
    if (typeof v === 'string' && v !== '') parts.push(v)
  }
  if (kind.startsWith('staff.') && typeof d.reason === 'string' && d.reason !== '') parts.push(`“${d.reason}”`)
  if (kind.startsWith('staff.') && typeof d.actor === 'string') parts.push(d.actor)
  return parts.join(' · ')
}

/** Timeline events under headings: today, this week (the 7 days before), earlier this month, then month by month. Newest first, as given. */
export function timelineSections<T extends { at: string }>(events: readonly T[], now: Date): { id: 'today' | 'week' | 'thisMonth' | 'month'; at: string; events: T[] }[] {
  const today = cairoDay(now)
  const week = addDays(today, -7)
  const out: { id: 'today' | 'week' | 'thisMonth' | 'month'; at: string; key: string; events: T[] }[] = []
  for (const e of events) {
    const day = cairoDay(e.at)
    const id = day === today ? 'today' : day > week ? 'week' : day.slice(0, 7) === today.slice(0, 7) ? 'thisMonth' : 'month'
    const key = id === 'month' ? day.slice(0, 7) : id
    const last = out.at(-1)
    if (last?.key === key) last.events.push(e)
    else out.push({ id, key, at: e.at, events: [e] })
  }
  return out.map(({ id, at, events: list }) => ({ id, at, events: list }))
}

/** "1,234" in both languages (Western digits; Arabic grouping is the same comma), like the Overview page. */
export function formatCount(n: number, locale: string): string {
  return new Intl.NumberFormat(intlLocale(locale)).format(n)
}

/** A job class without its namespace ("Modules\Inbox\…\SendReply" → "SendReply"); "unknown" stays as it is. */
export function shortJob(job: string): string {
  return job.split('\\').filter(Boolean).pop() ?? job
}

/** The failed-jobs watch, as GET /v1/admin/health returns it (null before its first run). */
export type FailedJobsWatch = components['schemas']['AdminFailedJobsWatch']

/** The top of the newest failures the watch reads per window (top_jobs counts these when `sampled`). */
export const WATCH_SAMPLE = 1000

export type WatchLine =
  | { kind: 'never' }
  | { kind: 'stale'; tone: 'danger'; checkedAt: string }
  | {
    kind: 'rate'
    tone: 'warning' | 'danger'
    state: 'warn' | 'alert'
    count: number
    since: string
    notifiedAt: string | null
    sampled: boolean
    /** an open alert inside its hold: failures dropped, but it stays open until closesAfter in case they come back */
    held: boolean
    closesAfter: string | null
    jobs: { job: string; short: string; count: number; lab: number }[]
    queues: { queue: string; count: number; lab: boolean }[]
  }
  | { kind: 'total'; tone: 'warning' | 'danger'; estimate: number | null; bytes: number; held: boolean; closesAfter: string | null }
  | { kind: 'ok'; checkedAt: string }

/**
 * What the Health page says about failed jobs, loudest first. Null (before the watch's first run) is a quiet note; a
 * stale reading comes first, since what follows it may be old; "all quiet" only when nothing else is said.
 * Never lime: that is only for a confirmed order.
 */
export function watchLines(w: FailedJobsWatch | null | undefined): WatchLine[] {
  if (!w) return [{ kind: 'never' }]
  const lines: WatchLine[] = []
  if (w.stale) lines.push({ kind: 'stale', tone: 'danger', checkedAt: w.checked_at })
  if (w.state !== 'ok') {
    lines.push({
      kind: 'rate',
      tone: w.state === 'alert' && !w.held ? 'danger' : 'warning', // held: calmer, the failures have dropped
      state: w.state,
      count: w.failed_last_5m,
      since: w.since,
      notifiedAt: w.notified_at,
      sampled: w.sampled,
      held: w.state === 'alert' && w.held,
      closesAfter: w.state === 'alert' && w.held ? w.closes_after : null,
      jobs: w.top_jobs.slice(0, 3).map((j) => ({ ...j, short: shortJob(j.job) })),
      queues: w.by_queue.filter((q) => q.count > 0),
    })
  }
  if (w.total_state === 'alert') {
    lines.push({ kind: 'total', tone: w.total_held ? 'warning' : 'danger', estimate: w.total_estimate, bytes: w.total_bytes, held: w.total_held, closesAfter: w.total_held ? w.total_closes_after : null })
  }
  if (!lines.length) lines.push({ kind: 'ok', checkedAt: w.checked_at })
  return lines
}

/**
 * What the page's live region says about the watch: one stable sentence per line that is not quiet, with no count and
 * no time in it. The page polls every 30 seconds and its relative times tick every minute; screen readers announce
 * a live region whenever its text changes, so the region must change only when the state does. Empty when all is
 * quiet (or the watch has not run) it is the stable 'ok' key, so that an alert closing is heard; the page speaks it
 * only after something else was announced.
 */
export function watchAnnouncement(lines: readonly WatchLine[]): ('stale' | 'warn' | 'alert' | 'held' | 'total' | 'totalHeld' | 'ok')[] {
  return lines.flatMap((l) => {
    if (l.kind === 'stale') return ['stale' as const]
    if (l.kind === 'rate') return [l.held ? 'held' as const : l.state]
    if (l.kind === 'total') return [l.held ? 'totalHeld' as const : 'total' as const]
    if (l.kind === 'ok') return ['ok' as const]
    return []
  })
}

/** queues[].failed counts the last 24 hours up to this many in all: past it, each count is a lower bound. */
export const FAILED_24H_CAP = 100_000

export function failed24hCapped(queues: readonly { failed: number }[]): boolean {
  return queues.reduce((sum, q) => sum + q.failed, 0) > FAILED_24H_CAP
}

/** The failed-jobs list's meta (#504): a filtered search can stop early (`partial`) and say how far back it got. */
export type FailedJobsMeta = components['schemas']['AdminFailedJobsMeta']

/**
 * What the failed-jobs list says under its rows, from the last page's meta. `shown` counts the rows on screen (every
 * page so far); `filtered` is whether the search had a job name.
 * - more: a full page, more to load;
 * - searched: the search stopped on its time budget after finding some ("Searched back to …", keep searching);
 * - noMatch: it stopped before finding any ("No match back to …", keep searching);
 * - none: a filtered search went through the whole window and found nothing ("None in the last 14 days");
 * - empty: nothing failed at all (no filter); end: everything is on screen.
 */
export type FailedJobsSearchState =
  | { kind: 'more' | 'none' | 'empty' | 'end' }
  | { kind: 'searched' | 'noMatch'; at: string }

export function failedJobsSearchState(meta: Pick<FailedJobsMeta, 'next_cursor' | 'partial' | 'searched_back_to'> | null | undefined, shown: number, filtered: boolean): FailedJobsSearchState {
  if (meta?.next_cursor) {
    if (meta.partial && meta.searched_back_to) return { kind: shown ? 'searched' : 'noMatch', at: meta.searched_back_to }
    return { kind: 'more' }
  }
  if (shown) return { kind: 'end' }
  return { kind: filtered ? 'none' : 'empty' }
}

/**
 * "14 Dec, 09:30" / "14 ديسمبر، 09:30", Cairo time, Western digits, in a first-strong isolate (U+2068…U+2069): the
 * Arabic date reads right to left, the English one left to right, and neither reorders the sentence around it.
 */
export function searchedBackTo(iso: string, locale: string): string {
  const text = new Intl.DateTimeFormat(intlLocale(locale), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'Africa/Cairo' }).format(new Date(iso))
  return `⁨${text}⁩`
}

/** A repository's last restore drill (#352): its result badge (an `ops.*` key) and tone. Never lime: that is only for a confirmed order. */
export function drillResult(d: { at: string | null; ok: boolean | null }): { key: 'drillPassed' | 'drillFailed' | 'drillNever'; tone: 'success' | 'danger' | 'neutral' } {
  if (d.at === null || d.ok === null) return { key: 'drillNever', tone: 'neutral' }
  return d.ok ? { key: 'drillPassed', tone: 'success' } : { key: 'drillFailed', tone: 'danger' }
}

/** How long a drill took, for `ops.took` ("12.3 s") or, from two minutes on, `ops.tookMin` ("5 min 1 s"). */
export function drillDuration(seconds: number | null): { key: 'took' | 'tookMin'; m: number; s: number } | null {
  if (seconds === null || !Number.isFinite(seconds) || seconds < 0) return null
  if (seconds < 120) return { key: 'took', m: 0, s: Math.round(seconds * 10) / 10 }
  const whole = Math.round(seconds)
  return { key: 'tookMin', m: Math.floor(whole / 60), s: whole % 60 }
}

export interface DrillRow { repo: number; kind: 'local' | 'offsite'; at: string | null; seconds: number | null; ok: boolean | null; due: boolean }

/**
 * The drill rows of an /admin/operations payload. During a deploy this HQ can meet the previous API, which has no
 * `drills`, only the flat `drill` (one drill, no kind): show that one as a row instead of failing on `undefined`.
 */
export function drillRows(ops: { drills?: DrillRow[] | null; drill?: { repo: number; at: string | null; seconds: number | null; ok: boolean; due: boolean } | null }): DrillRow[] {
  if (Array.isArray(ops.drills)) return ops.drills
  const d = ops.drill
  return d ? [{ repo: d.repo, kind: d.repo === 1 ? 'local' : 'offsite', at: d.at, seconds: d.seconds, ok: d.ok, due: d.due }] : []
}

/** A repository's own check (`ok` in backups.json): its badge key (an `ops.*` key) and tone; unknown (null or absent) shows nothing. */
export function repoHealth(ok: boolean | null | undefined): { key: 'repoOk' | 'repoFailing'; tone: 'success' | 'danger' } | null {
  if (ok === true) return { key: 'repoOk', tone: 'success' }
  if (ok === false) return { key: 'repoFailing', tone: 'danger' }
  return null
}

const STATE_RANK = ['operational', 'maintenance', 'degraded', 'outage']
interface Published { kind: string; status: string; impact: string; components: readonly string[]; resolved_at: string | null; scheduled_start?: string | null; scheduled_end?: string | null }
/**
 * What the public status page shows per component, by the API's own rule (StatusPage::build): maintenance that is
 * running shows its components as maintenance whatever the signals say, then an open incident only ever makes one look
 * worse (minor: degraded; major or critical: an outage).
 */
export function publicStates(signals: Record<string, string>, published: readonly Published[], components: readonly string[], now: number = Date.now()): Record<string, string> {
  const open = published.filter((i) => !i.resolved_at)
  const running = open.filter((i) => i.kind === 'maintenance' && (i.status === 'in_progress'
    || (i.status === 'scheduled' && !!i.scheduled_start && Date.parse(i.scheduled_start) < now && (!i.scheduled_end || Date.parse(i.scheduled_end) > now))))
  return Object.fromEntries(components.map((c) => {
    let state = running.some((i) => i.components.includes(c)) ? 'maintenance' : signals[c] ?? 'operational'
    for (const i of open) {
      if (i.kind !== 'incident' || !i.components.includes(c)) continue
      const declared = i.impact === 'major' || i.impact === 'critical' ? 'outage' : i.impact === 'minor' ? 'degraded' : 'operational'
      if (STATE_RANK.indexOf(declared) > STATE_RANK.indexOf(state)) state = declared
    }
    return [c, state]
  }))
}

/**
 * A cron line as a person says it: every minute, every n minutes, hourly. Anything else is null and stays a cron line:
 * its hour would need the scheduler's time zone, which the API does not send.
 */
export function cronWords(expression: string): { key: 'minute' | 'minutes' | 'hour'; n: number } | null {
  if (/^\* \* \* \* \*$/.test(expression)) return { key: 'minute', n: 1 }
  const step = /^\*\/(\d{1,2}) \* \* \* \*$/.exec(expression)
  if (step) return { key: 'minutes', n: Number(step[1]) }
  return /^\d{1,2} \* \* \* \*$/.test(expression) ? { key: 'hour', n: 1 } : null
}
