import type { components } from '~/types/api'
import { formatCount, intlLocale } from './admin'

/** One operational signal of platform:watch, as GET /v1/admin/health returns it in `alerts` (#100). */
export type OpsAlert = components['schemas']['AdminOpsAlert']
type Reading = components['schemas']['AdminOpsAlertReading']
export type OpsFamily = OpsAlert['family']

/** The runbook staff open from a banner: the section with that alert's first checks. */
export const OPS_RUNBOOK = 'https://github.com/abdo-shrief270/trik/blob/main/docs/runbooks/ops-alerts.md'
const RUNBOOK_ANCHORS = {
  queue_lag: 'queuelagqueue-a-queue-is-falling-behind',
  webhooks_backlog: 'webhooksbacklog-deliveries-piling-up',
  scheduler_overdue: 'scheduleroverdue-a-critical-task-is-late',
  backups_stale: 'backupsstale-backups-need-attention',
  'redis_memory.queue': 'redismemoryqueue-the-queues-redis-is-filling-up',
  'redis_memory.cache': 'redismemorycache-the-cache-is-nearly-full-warn-only',
  go: 'when-something-alerts',
  unknown: 'unknown',
} as const

/** The Go services have a runbook of their own (ADR 0017). */
export const GO_RUNBOOK = 'https://github.com/abdo-shrief270/trik/blob/main/docs/runbooks/go-services.md'

/** The runbook section for an alert: "Unknown" when the source can't be read, the family's own otherwise. */
export function runbookAnchor(a: Pick<OpsAlert, 'family' | 'subject' | 'state'>): string {
  if (a.family === 'go') return RUNBOOK_ANCHORS.go
  if (a.state === 'unknown') return RUNBOOK_ANCHORS.unknown
  if (a.family === 'redis_memory') return RUNBOOK_ANCHORS[a.subject === 'cache' ? 'redis_memory.cache' : 'redis_memory.queue']
  return RUNBOOK_ANCHORS[a.family]
}

/**
 * "45 seconds", "11 minutes", "3 hours 20 minutes", "2 days 1 hour" (Arabic: "3 ساعات و20 دقيقة"): an age or a delay
 * in the UI language, Western digits, its two largest units. Null (nothing waits, never ran) is an en dash.
 */
export function humanDuration(seconds: number | null | undefined, locale: string): string {
  if (seconds == null || !Number.isFinite(seconds)) return '–'
  const tag = intlLocale(locale)
  const unit = (n: number, u: 'day' | 'hour' | 'minute' | 'second') => new Intl.NumberFormat(tag, { style: 'unit', unit: u, unitDisplay: 'long' }).format(n)
  let s = Math.max(0, Math.round(seconds))
  if (s < 60) return unit(s, 'second')
  // past a minute, seconds are noise: round to the minute, then keep the two largest units that are not zero
  s = Math.round(s / 60) * 60
  const d = Math.floor(s / 86400)
  const h = Math.floor((s % 86400) / 3600)
  const m = Math.floor((s % 3600) / 60)
  const parts = d ? [unit(d, 'day'), ...(h ? [unit(h, 'hour')] : [])] : h ? [unit(h, 'hour'), ...(m ? [unit(m, 'minute')] : [])] : [unit(m, 'minute')]
  return new Intl.ListFormat(tag, { type: 'unit', style: 'narrow' }).format(parts)
}

/** "1.2 GB", "512 MB", isolated left to right (U+2066…U+2069) so it keeps its order inside an Arabic sentence. */
export function humanBytes(n: number): string {
  const text = n >= 1e9 ? `${(n / 1e9).toFixed(1)} GB` : n >= 1e6 ? `${(n / 1e6).toFixed(0)} MB` : `${Math.round(n / 1e3)} KB`
  return `⁦${text}⁩`
}

/** "83%", Western digits, isolated like the sizes. */
export function humanPercent(ratio: number): string {
  return `⁦${Math.round(ratio * 100)}%⁩`
}

/**
 * One fact of a reading: an i18n key under `health.alerts.fact` and its values, already formatted for the language.
 * `count` picks the form of the noun ("1 job", "2 jobs").
 * `code` is a name to print as code (a task, a queue), left to right; `items` is a list of such names.
 */
export type OpsFact = { key: string; params: Record<string, string>; count?: number; code?: string; items?: string[] }

/** The reasons the watch gives for a source it couldn't read, in HQ's words (others, an error class, print as code). */
const UNREADABLE = { 'maxmemory is not set': 'noMaxmemory', 'backups.json is missing or unreadable': 'noBackupStatus', 'no reading': 'noReading' } as const

/**
 * The key facts of a reading, per family: counts, ages and names only (the API sends nothing else). An unreadable
 * source (reading null) has one fact, why; a field the API left out is skipped, never printed as "undefined".
 */
export function alertFacts(a: Pick<OpsAlert, 'family' | 'reading' | 'reason' | 'readable'>, locale: string): OpsFact[] {
  const r: Reading | null = a.reading
  const n = (v: number) => formatCount(v, locale)
  const age = (v: number | null | undefined) => humanDuration(v, locale)
  const facts: OpsFact[] = []
  if (!a.readable || !r) {
    const known = a.reason ? UNREADABLE[a.reason as keyof typeof UNREADABLE] : undefined
    if (known) facts.push({ key: `unreadable.${known}`, params: {} })
    else if (a.reason) facts.push({ key: 'unreadable.error', params: {}, code: a.reason })
    else facts.push({ key: 'unreadable.noReason', params: {} })
    if (!r) return facts
  }
  if (a.family === 'queue_lag') {
    if (r.oldest_seconds != null) facts.push({ key: 'oldestJob', params: { age: age(r.oldest_seconds) } })
    if (r.pending != null) facts.push({ key: 'pendingJobs', params: { n: n(r.pending) }, count: r.pending })
  } else if (a.family === 'webhooks_backlog') {
    if (r.pending != null) facts.push({ key: r.capped ? 'deliveriesCapped' : 'deliveries', params: { n: n(r.pending) }, count: r.pending })
    if (r.oldest_seconds != null) facts.push({ key: 'oldestDelivery', params: { age: age(r.oldest_seconds) } })
    for (const s of r.by_source ?? []) {
      if (s.pending <= 0) continue
      facts.push({ key: s.oldest_seconds == null ? `source.${s.source}NoAge` : `source.${s.source}`, params: { n: n(s.pending), age: age(s.oldest_seconds) } })
    }
  } else if (a.family === 'scheduler_overdue') {
    for (const task of r.tasks ?? []) facts.push({ key: 'taskLate', params: { age: age(task.overdue_seconds) }, code: task.task })
    if (r.unseen?.length) facts.push({ key: 'tasksUnseen', params: {}, items: [...r.unseen] })
  } else if (a.family === 'backups_stale') {
    for (const reason of r.reasons ?? []) {
      if (reason === 'not_ok') facts.push({ key: 'backup.not_ok', params: { n: n(r.problems ?? 0) } })
      else if (reason === 'check_stale') facts.push({ key: r.check_age_seconds == null ? 'backup.check_never' : 'backup.check_stale', params: { age: age(r.check_age_seconds) } })
      else facts.push({ key: `backup.${reason}`, params: {} })
    }
    facts.push({ key: r.last_backup_age_seconds == null ? 'backup.lastNever' : 'backup.last', params: { age: age(r.last_backup_age_seconds) } })
    facts.push({ key: r.last_full_age_seconds == null ? 'backup.fullNever' : 'backup.full', params: { age: age(r.last_full_age_seconds) } })
    if (r.check_age_seconds != null && !r.reasons?.includes('check_stale')) facts.push({ key: 'backup.checked', params: { age: age(r.check_age_seconds) } })
  } else if (a.family === 'redis_memory') {
    if (r.used_bytes != null && r.max_bytes != null) {
      facts.push({ key: 'memory', params: { used: humanBytes(r.used_bytes), max: humanBytes(r.max_bytes), percent: humanPercent(r.ratio ?? (r.max_bytes ? r.used_bytes / r.max_bytes : 0)) } })
    }
    if (r.policy) facts.push({ key: 'policy', params: {}, code: r.policy })
  } else if (a.family === 'go') {
    if (r.pending != null) facts.push({ key: 'records', params: { n: n(r.pending) }, count: r.pending })
    if (r.services?.length) facts.push({ key: 'services', params: {}, items: [...r.services] })
    if (r.count != null) facts.push({ key: r.topics ? 'putAside' : 'refused', params: { n: n(r.count) }, count: r.count })
    if (r.topics?.length) facts.push({ key: 'topics', params: {}, items: [...r.topics] })
    if (r.behind_seconds) facts.push({ key: 'forLong', params: { age: age(r.behind_seconds) } })
    if (r.free_bytes != null && r.min_bytes != null) facts.push({ key: r.refusing ? 'diskRefusing' : 'diskFree', params: { free: humanBytes(r.free_bytes), min: humanBytes(r.min_bytes) } })
  }
  return facts
}

export type OpsAlertLine = {
  key: string
  family: OpsFamily
  state: 'alert' | 'warn' | 'unknown'
  /** an open alert inside its hold is calmer (warning): the reading is already back under the line */
  tone: 'danger' | 'warning' | 'neutral'
  /** the i18n key under `health.alerts.title`, and the name it takes (the queue) */
  title: string
  subject: string
  since: string
  notifiedAt: string | null
  held: boolean
  closesAfter: string | null
  facts: OpsFact[]
  runbook: string
}

const LOUDNESS = { alert: 0, unknown: 1, warn: 2, ok: 3 } as const

/**
 * What the Health page says about the watch's other signals. The rows that need eyes, loudest first (alert, unknown,
 * warn: the API's order, enforced here too, keeping the API's order inside a state); the quiet ones are only counted.
 * `stale` (the watch itself stopped) is said once for all rows: every reading below it may be old.
 * Never lime: that is only for a confirmed order.
 */
export function opsAlertLines(alerts: readonly OpsAlert[] | null | undefined, locale: string): { lines: OpsAlertLine[]; ok: number; total: number; stale: boolean; checkedAt: string | null } {
  const all = [...(alerts ?? [])]
  const shown = all.filter((a) => a.state !== 'ok').map((a, i) => ({ a, i })).sort((x, y) => LOUDNESS[x.a.state] - LOUDNESS[y.a.state] || x.i - y.i).map(({ a }) => a)
  const lines = shown.map((a): OpsAlertLine => {
    const state = a.state as OpsAlertLine['state']
    const held = state === 'alert' && a.held
    return {
      key: a.key,
      family: a.family,
      state,
      tone: state === 'unknown' ? 'neutral' : state === 'alert' && !held ? 'danger' : 'warning',
      title: state === 'unknown' ? `unknown.${titleKey(a)}` : titleKey(a),
      subject: a.subject ?? '',
      since: a.since,
      notifiedAt: a.notified_at,
      held,
      closesAfter: held ? a.closes_after : null,
      facts: alertFacts(a, locale),
      runbook: `${a.family === 'go' ? GO_RUNBOOK : OPS_RUNBOOK}#${runbookAnchor(a)}`,
    }
  })
  const checked = all.map((a) => a.checked_at).sort()
  return { lines, ok: all.length - shown.length, total: all.length, stale: all.some((a) => a.stale), checkedAt: checked.length ? checked[checked.length - 1]! : null }
}

function titleKey(a: Pick<OpsAlert, 'family' | 'subject'>): string {
  if (a.family === 'go') return `go_${(a.subject ?? '').replace('.', '_')}`
  return a.family === 'redis_memory' ? (a.subject === 'cache' ? 'redis_cache' : 'redis_queue') : a.family
}

/**
 * What the page's live region says: per state that is open, the title keys behind it, with no count and no time (the
 * page polls every 30 seconds; a live region must change only when a state does). `ok` when nothing is open, which
 * the page speaks only after something else was announced.
 *
 * `stoppedSaid`: the failed-jobs region already says "the watch has stopped". It is one watch (`platform:watch`), so
 * a stop is announced once, there: here it is left out, and with nothing else open this region stays silent (not
 * "all clear": the readings are old).
 */
export function opsAnnouncement(view: { lines: readonly OpsAlertLine[]; stale: boolean }, stoppedSaid = false): { key: 'stale' | 'alert' | 'held' | 'unknown' | 'warn' | 'ok'; titles: string[] }[] {
  const out: { key: 'stale' | 'alert' | 'held' | 'unknown' | 'warn' | 'ok'; titles: string[] }[] = []
  if (view.stale && !stoppedSaid) out.push({ key: 'stale', titles: [] })
  for (const key of ['alert', 'held', 'unknown', 'warn'] as const) {
    const of = view.lines.filter((l) => (key === 'alert' ? l.state === 'alert' && !l.held : key === 'held' ? l.held : l.state === key))
    if (of.length) out.push({ key, titles: of.map((l) => l.key) })
  }
  if (!out.length && !(view.stale && stoppedSaid)) out.push({ key: 'ok', titles: [] })
  return out
}
