import { ago, cairoMonth, cairoTime, cairoWindow, dayCount, duration, has, type Lang, list, percent, shown, tally, translate } from './i18n'
import type { Component, DayCounts, Incident } from './status'

/**
 * What the page shows about an incident, worked out once for the Vue page and the Worker's prerender, so both say
 * the same thing. Everything here comes from the incident itself: nothing is invented.
 */
export type Tone = 'ok' | 'warn' | 'bad' | 'info' | 'mute'
export type Edge = 'operational' | 'degraded' | 'outage' | 'maintenance'

const STATUS_TONE: Record<string, Tone> = {
  investigating: 'mute', identified: 'warn', monitoring: 'info', resolved: 'ok', scheduled: 'mute', in_progress: 'info', completed: 'ok',
}
const IMPACTS = ['none', 'minor', 'major', 'critical']

export function statusTone(status: string): Tone {
  return STATUS_TONE[status] ?? 'mute'
}

/** A status the page has words for; anything else (a status added to the API later, or none) shows no chip. */
export function statusLabel(status: string, lang: Lang): string {
  return has(lang, `status.${status}`) ? translate(lang, `status.${status}`) : ''
}

function impactOf(i: Incident): string {
  return IMPACTS.includes(i.impact) ? i.impact : 'none'
}

/** The colour of the "Incident · minor" chip: minor is slow (yellow), major and critical are down (red). */
export function kindTone(i: Incident): Tone {
  if (i.kind === 'maintenance') return 'info'
  return i.impact === 'major' || i.impact === 'critical' ? 'bad' : 'warn'
}

export function kindLabel(i: Incident, lang: Lang, line = false): string {
  const group = line ? 'kindLine' : 'kind'
  return translate(lang, i.kind === 'maintenance' ? `${group}.maintenance` : `${group}.incident.${impactOf(i)}`)
}

/** "Minor: slow, not down". Maintenance has no impact to speak of. */
export function impactLabel(i: Incident, lang: Lang): string {
  return i.kind === 'maintenance' ? '' : translate(lang, `impact.${impactOf(i)}`)
}

/** The card's edge: blue for maintenance, green once resolved, yellow for a minor incident, red otherwise. */
export function edge(i: Incident): Edge {
  if (i.kind === 'maintenance') return 'maintenance'
  if (i.resolved_at) return 'operational'
  return i.impact === 'minor' || i.impact === 'none' ? 'degraded' : 'outage'
}

export interface Span { ms: number; state: 'done' | 'ongoing' | 'planned' }

/**
 * How long it lasted (resolved), has lasted so far (open), or is planned to last (maintenance that hasn't started).
 * Null when the dates don't say (missing, or an end before the start).
 */
export function span(i: Incident, now: number): Span | null {
  const start = Date.parse((i.kind === 'maintenance' && i.scheduled_start) || i.started_at)
  if (Number.isNaN(start) || start <= 0) return null
  const of = (end: number, state: Span['state']): Span | null => (Number.isNaN(end) || end < start ? null : { ms: end - start, state })
  if (i.resolved_at) return of(Date.parse(i.resolved_at), 'done')
  if (i.kind === 'maintenance' && start > now) return i.scheduled_end ? of(Date.parse(i.scheduled_end), 'planned') : null
  return of(now, 'ongoing')
}

/** "52 min", "1 h 12 min so far", "Planned: 25 min"; empty when unknown. */
export function spanLabel(i: Incident, lang: Lang, now: number, long = false): string {
  const s = span(i, now)
  if (!s) return ''
  const d = duration(s.ms, lang, long)
  return s.state === 'ongoing' ? translate(lang, 'soFar', { d }) : s.state === 'planned' ? translate(lang, 'planned', { d }) : d
}

/**
 * The line under a card's title: a maintenance's planned window, or when a resolved incident ran and for how long
 * ("9 December, 14:10 – 15:02 Cairo time · lasted 52 minutes"). An open incident has none: its updates say it.
 */
export function windowLine(i: Incident, lang: Lang, now: number): string {
  if (i.kind === 'maintenance') return i.scheduled_start && i.scheduled_end ? cairoWindow(i.scheduled_start, i.scheduled_end, lang, now) : ''
  if (!i.resolved_at) return ''
  const line = cairoWindow(i.started_at, i.resolved_at, lang, now)
  const s = span(i, now)
  return line && s ? `${line} · ${translate(lang, 'lasted', { d: duration(s.ms, lang, true) })}` : line
}

export function componentNames(components: Component[], lang: Lang, short = false): string {
  return list(components.map((c) => translate(lang, `${short ? 'short' : 'component'}.${c}`)), lang)
}

export function affectsLine(i: Incident, lang: Lang): string {
  return i.components.length ? translate(lang, 'affects', { list: componentNames(i.components, lang) }) : ''
}

export interface UpdateView { status: string; label: string; tone: Tone; body: string; at: string; time: string }

/** The timeline, newest first as the API sends it: "Today, 10:20 · 22 minutes ago" (`now` decides what today is). */
export function updatesOf(i: Incident, lang: Lang, now: number, limit?: number): UpdateView[] {
  return (limit === undefined ? i.updates : i.updates.slice(0, limit)).map((u) => ({
    status: u.status, label: statusLabel(u.status, lang), tone: statusTone(u.status), body: shown(u.body[lang], lang), at: u.at,
    time: [cairoTime(u.at, lang, { now }), ago(u.at, lang, now)].filter(Boolean).join(' · '),
  }))
}

/** The "About this incident" panel: label and value pairs, only the ones the incident's own data answers. */
export function aboutRows(i: Incident, lang: Lang, now: number): { key: string; label: string; value: string; status?: string }[] {
  const t = (k: string) => translate(lang, `row.${k}`)
  const s = span(i, now)
  const start = (i.kind === 'maintenance' && i.scheduled_start) || i.started_at
  const rows: { key: string; label: string; value: string; status?: string }[] = []
  const started = cairoTime(start, lang, { now })
  if (started && Date.parse(start) > 0) rows.push({ key: 'started', label: t(s?.state === 'planned' ? 'starts' : 'started'), value: started })
  if (i.resolved_at) rows.push({ key: 'ended', label: t('ended'), value: cairoTime(i.resolved_at, lang, { now }) })
  else if (i.kind === 'maintenance' && i.scheduled_end) rows.push({ key: 'plannedEnd', label: t('plannedEnd'), value: cairoTime(i.scheduled_end, lang, { now }) })
  if (s) {
    const d = duration(s.ms, lang)
    rows.push({ key: 'span', label: t(s.state === 'ongoing' ? 'lasting' : s.state === 'planned' ? 'plannedLength' : 'lasted'), value: s.state === 'ongoing' ? translate(lang, 'soFar', { d }) : d })
  }
  if (statusLabel(i.status, lang)) rows.push({ key: 'status', label: t('status'), value: statusLabel(i.status, lang), status: i.status })
  if (impactLabel(i, lang)) rows.push({ key: 'impact', label: t('impact'), value: impactLabel(i, lang) })
  if (i.components.length) rows.push({ key: 'affects', label: t('affects'), value: componentNames(i.components, lang) })
  return rows.filter((r) => r.value)
}

/**
 * A system's uptime in words. `over` names the days it was worked out from: the ones with checks, so a page that has
 * run for nine days says nine, not ninety. "No data" before the first check.
 */
export function uptimeWords(total: number | null, days: (DayCounts | null)[], lang: Lang): { short: string; over: string } {
  if (total === null) return { short: translate(lang, 'noData'), over: translate(lang, 'noData') }
  const n = percent(total)
  return { short: translate(lang, 'uptime', { n }), over: translate(lang, 'uptimeOver', { n, days: dayCount(days.filter(Boolean).length, lang) }) }
}

export type Filter = 'all' | 'incident' | 'maintenance'

export function counts(incidents: Incident[]): Record<Filter, number> {
  const maintenance = incidents.filter((i) => i.kind === 'maintenance').length
  return { all: incidents.length, incident: incidents.length - maintenance, maintenance }
}

export interface Month { key: string; title: string; tally: string; list: Incident[] }

/** The history, grouped by Cairo month, newest month first, each with its own counts ("2 incidents, 1 maintenance"). */
export function byMonth(incidents: Incident[], lang: Lang, filter: Filter = 'all'): Month[] {
  const groups = new Map<string, Month>()
  const sorted = incidents.filter((i) => (filter === 'all' || i.kind === filter) && !Number.isNaN(Date.parse(i.started_at)))
    .sort((a, b) => Date.parse(b.started_at) - Date.parse(a.started_at))
  for (const i of sorted) {
    const m = cairoMonth(i.started_at, lang)
    if (!m) continue
    const g = groups.get(m.key) ?? { ...m, tally: '', list: [] }
    g.list.push(i)
    groups.set(m.key, g)
  }
  return [...groups.values()].map((g) => {
    const c = counts(g.list)
    return { ...g, tally: tally(c.incident, c.maintenance, lang) }
  })
}

/** The home page's two lists: what is open (or planned) now, and what was resolved lately. */
export function split(incidents: Incident[]): { open: Incident[]; past: Incident[] } {
  return { open: incidents.filter((i) => !i.resolved_at), past: incidents.filter((i) => i.resolved_at) }
}

/**
 * How far this device's clock is off, from the answer's own Date (set at Cloudflare's edge). Phones an hour off are
 * common (summer time): without this, such a phone reads "checked 1 hour ago: checks are late" on a healthy page.
 * Under two minutes it is only a cached answer's age.
 */
export function clockSkew(date: string | null, local: number): number {
  const ms = Date.parse(date ?? '')
  return Number.isNaN(ms) || Math.abs(ms - local) <= 120_000 ? 0 : ms - local
}

/** The checks stopped: what the Worker said, or five minutes without one (a page left open while it can't refresh). */
export function isStale(s: { stale: boolean; checked_at: string | null }, now: number): boolean {
  return s.stale || !s.checked_at || now - Date.parse(s.checked_at) > 5 * 60_000
}
