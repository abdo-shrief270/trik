import { cairoDay, cleanIncident, COMPONENTS, type Component, type DayCounts, type Incident, isState, overall, type ServerStatus, type State, type States, uptime } from '../shared/status'

/** Raw minutes are kept 7 days, daily rollups 400 days. */
const KEEP_MINUTES = 7 * 24 * 60
const KEEP_DAYS = 400

/**
 * Records one minute. A minute is written once: a retried Cron run can't count it twice in the daily rollup
 * (only the rows that were new are added to it).
 */
export async function recordMinute(db: D1Database, minute: number, states: States): Promise<void> {
  const inserted = await db.batch(COMPONENTS.map((c) =>
    db.prepare('insert or ignore into minute_state (component, minute, state) values (?, ?, ?)').bind(c, minute, states[c])))
  const day = cairoDay(minute * 60_000)
  const adds = COMPONENTS.filter((_, i) => (inserted[i]?.meta.changes ?? 0) > 0).map((c) => {
    const col = states[c]
    if (!isState(col)) throw new Error('not a state') // it names a column: only the four known states
    return db.prepare(`insert into daily (component, day, ${col}) values (?, ?, 1)
      on conflict (component, day) do update set ${col} = ${col} + 1`).bind(c, day)
  })
  if (adds.length) await db.batch(adds)
}

/** Once an hour: drops minutes older than 7 days and days older than 400. */
export async function prune(db: D1Database, minute: number): Promise<void> {
  await db.batch([
    db.prepare('delete from minute_state where minute < ?').bind(minute - KEEP_MINUTES),
    db.prepare('delete from daily where day < ?').bind(cairoDay((minute - KEEP_DAYS * 24 * 60) * 60_000)),
  ])
}

/** Keeps the last /v1/status the API answered, and a copy of every incident in it (history outlives /v1/status). */
export async function saveServer(db: D1Database, server: ServerStatus, nowSeconds: number): Promise<void> {
  await db.batch([
    db.prepare('insert into snapshot (key, json, fetched_at) values (?, ?, ?) on conflict (key) do update set json = excluded.json, fetched_at = excluded.fetched_at')
      .bind('server', JSON.stringify(server), nowSeconds),
    ...server.incidents.map((i) => db.prepare('insert into incidents (id, started_at, json) values (?, ?, ?) on conflict (id) do update set started_at = excluded.started_at, json = excluded.json')
      .bind(i.id, i.started_at, JSON.stringify(i))),
  ])
}

export async function lastServer(db: D1Database): Promise<{ server: ServerStatus; fetchedAt: number } | null> {
  const row = await db.prepare('select json, fetched_at from snapshot where key = ?').bind('server').first<{ json: string; fetched_at: number }>()
  return row ? { server: JSON.parse(row.json) as ServerStatus, fetchedAt: row.fetched_at } : null
}

export interface Summary {
  checked_at: string | null
  stale: boolean
  overall: State
  components: { key: Component; state: State }[]
  incidents: Incident[]
}

/** Now: the last minute's states, and the incidents open or resolved in the last 14 days. Stale when the checks stopped. */
export async function summary(db: D1Database, nowMs: number): Promise<Summary> {
  const latest = await db.prepare('select max(minute) as m from minute_state').first<{ m: number | null }>()
  const minute = latest?.m ?? null
  const rows = minute === null ? [] : (await db.prepare('select component, state from minute_state where minute = ?').bind(minute).all<{ component: string; state: string }>()).results
  const states: Partial<States> = {}
  for (const r of rows) if ((COMPONENTS as readonly string[]).includes(r.component) && isState(r.state)) states[r.component as Component] = r.state
  const server = await lastServer(db)
  const recent = nowMs - 14 * 86_400_000
  return {
    checked_at: minute === null ? null : new Date(minute * 60_000).toISOString(),
    stale: minute === null || nowMs - minute * 60_000 > 5 * 60_000,
    overall: overall(states),
    components: COMPONENTS.map((c) => ({ key: c, state: states[c] ?? 'operational' })),
    incidents: (server?.server.incidents ?? []).filter((i) => !i.resolved_at || Date.parse(i.resolved_at) > recent),
  }
}

export interface History {
  days: string[]
  components: Record<Component, { uptime: number | null; days: (DayCounts | null)[] }>
}

/** The last `n` Cairo days per component, oldest first, with the uptime over them. */
export async function history(db: D1Database, nowMs: number, n = 90): Promise<History> {
  const days = Array.from({ length: n }, (_, i) => cairoDay(nowMs - (n - 1 - i) * 86_400_000))
  const rows = (await db.prepare('select component, day, operational, maintenance, degraded, outage from daily where day >= ?').bind(days[0]).all<DayCounts & { component: string; day: string }>()).results
  const by = new Map(rows.map((r) => [`${r.component}/${r.day}`, r]))
  const components = {} as History['components']
  for (const c of COMPONENTS) {
    const list = days.map((d) => {
      const r = by.get(`${c}/${d}`)
      return r ? { operational: r.operational, maintenance: r.maintenance, degraded: r.degraded, outage: r.outage } : null
    })
    const sum = list.reduce<DayCounts>((a, d) => (d ? { operational: a.operational + d.operational, maintenance: a.maintenance + d.maintenance, degraded: a.degraded + d.degraded, outage: a.outage + d.outage } : a),
      { operational: 0, maintenance: 0, degraded: 0, outage: 0 })
    components[c] = { uptime: uptime(sum), days: list }
  }
  return { days, components }
}

export async function incident(db: D1Database, id: string): Promise<Incident | null> {
  const row = await db.prepare('select json from incidents where id = ?').bind(id).first<{ json: string }>()
  return row ? cleanIncident(JSON.parse(row.json)) : null
}

/** Past incidents and maintenance, newest first (a year at most). */
export async function incidents(db: D1Database): Promise<Incident[]> {
  const rows = (await db.prepare('select json from incidents order by started_at desc limit 200').all<{ json: string }>()).results
  return rows.map((r) => cleanIncident(JSON.parse(r.json))).filter((i): i is Incident => i !== null)
}
