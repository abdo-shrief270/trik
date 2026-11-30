/**
 * What the status page knows, shared by the Worker and the page (#441). Component keys and states match
 * `GET /v1/status` (#440).
 */
export const COMPONENTS = ['website', 'web_app', 'api', 'whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'realtime', 'email'] as const
export type Component = (typeof COMPONENTS)[number]
export type State = 'operational' | 'maintenance' | 'degraded' | 'outage'
export type States = Record<Component, State>

/** Everything that runs on Trik's server: it can't work while the API is down. */
export const SERVER_SIDE: readonly Component[] = ['api', 'whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'realtime', 'email']

const RANK: Record<State, number> = { operational: 0, maintenance: 1, degraded: 2, outage: 3 }

export function worst(a: State, b: State): State {
  return RANK[b] > RANK[a] ? b : a
}

export function overall(states: Partial<States>): State {
  return Object.values(states).reduce<State>((acc, s) => worst(acc, s), 'operational')
}

export function isState(v: unknown): v is State {
  return typeof v === 'string' && v in RANK
}

export interface Bilingual { ar: string; en: string }

export interface Incident {
  id: string
  kind: 'incident' | 'maintenance'
  status: string
  impact: string
  components: Component[]
  title: Bilingual
  started_at: string
  resolved_at: string | null
  scheduled_start: string | null
  scheduled_end: string | null
  updates: { status: string; body: Bilingual; at: string }[]
}

/** The parts of /v1/status the Worker keeps: anything else in it is dropped. */
export interface ServerStatus {
  components: Partial<States>
  incidents: Incident[]
}

/** Maintenance running at `now` (in progress, or scheduled and inside its window): its components. */
export function inMaintenance(incidents: Incident[], now: Date): Set<Component> {
  const out = new Set<Component>()
  for (const i of incidents) {
    if (i.kind !== 'maintenance' || i.resolved_at) continue
    const started = i.scheduled_start ? Date.parse(i.scheduled_start) <= now.getTime() : false
    const notOver = !i.scheduled_end || Date.parse(i.scheduled_end) > now.getTime()
    if (i.status === 'in_progress' || (i.status === 'scheduled' && started && notOver)) i.components.forEach((c) => out.add(c))
  }
  return out
}

/**
 * One minute's states, from the Worker's own probes and what the API reported.
 *
 * - The website, web app and API: the worse of the probe and the API's own word (its incidents and maintenance).
 * - The rest: what the API computed. When the API is down, everything on the server is down with it; when only
 *   /v1/status didn't answer, the server's parts are "degraded" (we can't tell, so we don't say all is well).
 * - Running maintenance (from the API, or from the last copy when the API is down, as it is during a planned window)
 *   shows as maintenance: expected, not broken.
 */
export function combine(probes: Partial<Record<'website' | 'web_app' | 'api', State>>, server: ServerStatus | null, maintenance: Set<Component>): States {
  const apiDown = probes.api === 'outage'
  const out = {} as States
  for (const c of COMPONENTS) {
    const reported = server?.components[c]
    const probed = (probes as Partial<Record<Component, State>>)[c]
    let state: State
    if (probed !== undefined) state = worst(probed, reported ?? 'operational')
    else if (apiDown) state = 'outage'
    else state = reported ?? 'degraded'
    if (apiDown && SERVER_SIDE.includes(c)) state = 'outage'
    if (maintenance.has(c)) state = 'maintenance'
    out[c] = state
  }
  return out
}

/** The day (YYYY-MM-DD) in Cairo, where Trik's sellers are. */
export function cairoDay(ms: number): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Cairo', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(ms))
}

export interface DayCounts { operational: number; maintenance: number; degraded: number; outage: number }

/** Uptime: the share of minutes not in outage (degraded and maintenance minutes count as up). */
export function uptime(d: DayCounts): number | null {
  const total = d.operational + d.maintenance + d.degraded + d.outage
  return total === 0 ? null : (total - d.outage) / total
}

/** One bar's colour: red from 5 outage minutes, yellow for any outage or 15 degraded minutes, blue for maintenance. */
export function dayState(d: DayCounts | null): State | null {
  if (!d || uptime(d) === null) return null
  if (d.outage >= 5) return 'outage'
  if (d.outage > 0 || d.degraded >= 15) return 'degraded'
  if (d.maintenance > 0) return 'maintenance'
  return 'operational'
}

/** Keeps only the fields the page uses from an incident the API sent: never anything else. */
export function cleanIncident(v: unknown): Incident | null {
  if (!v || typeof v !== 'object') return null
  const i = v as Record<string, unknown>
  const text = (x: unknown): Bilingual | null => {
    const b = x as Record<string, unknown> | null
    return b && typeof b.ar === 'string' && typeof b.en === 'string' ? { ar: b.ar.slice(0, 2000), en: b.en.slice(0, 2000) } : null
  }
  const str = (x: unknown) => (typeof x === 'string' ? x.slice(0, 64) : null)
  const title = text(i.title)
  if (typeof i.id !== 'string' || !/^[0-9a-f-]{36}$/i.test(i.id) || !title || (i.kind !== 'incident' && i.kind !== 'maintenance')) return null
  return {
    id: i.id, kind: i.kind, status: str(i.status) ?? 'investigating', impact: str(i.impact) ?? 'none',
    components: (Array.isArray(i.components) ? i.components : []).filter((c): c is Component => (COMPONENTS as readonly string[]).includes(c as string)),
    title, started_at: str(i.started_at) ?? new Date(0).toISOString(), resolved_at: str(i.resolved_at),
    scheduled_start: str(i.scheduled_start), scheduled_end: str(i.scheduled_end),
    updates: (Array.isArray(i.updates) ? i.updates : []).flatMap((u) => {
      const body = text((u as Record<string, unknown>)?.body)
      const r = u as Record<string, unknown>
      return body ? [{ status: str(r.status) ?? '', body, at: str(r.at) ?? '' }] : []
    }).slice(0, 100),
  }
}

/** Reads /v1/status's `data`: component states and incidents, typed and filtered. */
export function parseServerStatus(v: unknown): ServerStatus | null {
  const d = (v as { data?: unknown } | null)?.data as Record<string, unknown> | undefined
  if (!d || !Array.isArray(d.components)) return null
  const components: Partial<States> = {}
  for (const c of d.components as { key?: unknown; state?: unknown }[]) {
    if ((COMPONENTS as readonly string[]).includes(c?.key as string) && isState(c?.state)) components[c.key as Component] = c.state
  }
  const incidents = (Array.isArray(d.incidents) ? d.incidents : []).map(cleanIncident).filter((i): i is Incident => i !== null)
  return { components, incidents }
}
