/** Pure helpers for the admin app (tested in tests/unit). */

export interface ApiProblem {
  status: number
  code: string
  detail?: string
  errors?: Record<string, string[]>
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
    const b = body as { code: string; detail?: unknown; errors?: unknown }
    return {
      status,
      code: b.code,
      detail: typeof b.detail === 'string' ? b.detail : undefined,
      errors: b.errors && typeof b.errors === 'object' ? (b.errors as Record<string, string[]>) : undefined,
    }
  }
  return { status, code: status === 0 ? 'network' : status === 404 ? 'not-found' : status >= 500 ? 'server-error' : 'generic' }
}

/** What to do with a failed admin request. */
export function failureKind(p: ApiProblem): 'signed-out' | 'step-up' | 'other' {
  // 404 on /admin/* means "not staff, or no longer": the admin API hides itself
  if (p.code === 'admin-session-expired' || p.status === 404 || p.status === 401) return p.code === 'step-up-required' ? 'step-up' : 'signed-out'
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

/** "12 min ago", "3 days ago", "in 2 hours", in the UI language, with Western digits in both (the brand book). */
export function relativeTime(iso: string, locale: string, now: number = Date.now()): string {
  const seconds = Math.round((new Date(iso).getTime() - now) / 1000)
  const units: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]]
  const rtf = new Intl.RelativeTimeFormat(locale === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB', { numeric: 'auto' })
  for (const [unit, size] of units) {
    if (Math.abs(seconds) >= size) return rtf.format(Math.round(seconds / size), unit)
  }
  return rtf.format(0, 'minute')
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
