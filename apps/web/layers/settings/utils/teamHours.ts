/**
 * Pure logic of Settings › Team & hours (#59, #58, #84, #86, #132, #231): the weekly hours editor and its checks,
 * closures, the minutes fields, and what the rules page sends. Tested in tests/unit/teamHours.spec.ts.
 */

/** The week as Egypt reads it: Saturday first. The API's keys. */
export const WEEKDAYS = ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'] as const
export type Weekday = (typeof WEEKDAYS)[number]
export interface TimeRange { from: string; to: string }
export type WeekHours = Record<Weekday, TimeRange[]>
export interface Closure { from: string; to?: string; name?: string | null }

export const MAX_RANGES = 4
export const MAX_CLOSURES = 100

/** "09:30" → 570; "24:00" → 1440 (only as an end); anything else → null. */
export function toMinutes(value: string | null | undefined): number | null {
  const m = /^(\d{2}):(\d{2})$/.exec(value ?? '')
  if (!m) return null
  const h = Number(m[1])
  const min = Number(m[2])
  if (min > 59 || h > 24 || (h === 24 && min !== 0)) return null
  return h * 60 + min
}

/** 570 → "09:30". */
export const fromMinutes = (n: number): string => `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`

/** Every half hour of a day. `end`: 00:30 … 24:00 (a range's end), else 00:00 … 23:30 (its start). */
export function timeOptions(end = false, extra?: string | null): string[] {
  const list = Array.from({ length: 48 }, (_, i) => fromMinutes((i + (end ? 1 : 0)) * 30))
  // hours saved through the API at another minute (09:15) stay selectable
  if (extra && toMinutes(extra) !== null && !list.includes(extra)) list.push(extra)
  return list.sort((a, b) => (toMinutes(a) ?? 0) - (toMinutes(b) ?? 0))
}

export type RangeError = 'format' | 'order' | 'overlap'

/**
 * What is wrong with each range of one day, in the order shown: a time that isn't one, an end that isn't after its
 * start, or a range that overlaps an earlier one (touching ranges, 13:00 then 13:00, are fine).
 */
export function dayErrors(ranges: readonly TimeRange[]): (RangeError | null)[] {
  return ranges.map((r, i) => {
    const from = toMinutes(r.from)
    const to = toMinutes(r.to)
    if (from === null || to === null || from >= 1440) return 'format'
    if (to <= from) return 'order'
    const clash = ranges.some((o, j) => {
      if (j >= i) return false
      const a = toMinutes(o.from)
      const b = toMinutes(o.to)
      return a !== null && b !== null && b > a && from < b && a < to
    })
    return clash ? 'overlap' : null
  })
}

export const emptyWeek = (): WeekHours => ({ sat: [], sun: [], mon: [], tue: [], wed: [], thu: [], fri: [] })

/** The API's days (any may be missing) as a full week of fresh objects. */
export function toWeek(days: Partial<Record<Weekday, readonly TimeRange[]>> | null | undefined): WeekHours {
  const week = emptyWeek()
  for (const d of WEEKDAYS) week[d] = (days?.[d] ?? []).map((r) => ({ from: r.from, to: r.to }))
  return week
}

export const weekValid = (week: WeekHours): boolean => WEEKDAYS.every((d) => week[d].length <= MAX_RANGES && dayErrors(week[d]).every((e) => !e))

/** No day has hours: with working hours on, the business would be closed all week. */
export const weekEmpty = (week: WeekHours): boolean => WEEKDAYS.every((d) => !week[d].length)

/** What is sent: each day's ranges, earliest first. */
export function cleanWeek(week: WeekHours): WeekHours {
  const out = emptyWeek()
  for (const d of WEEKDAYS) out[d] = [...week[d]].sort((a, b) => (toMinutes(a.from) ?? 0) - (toMinutes(b.from) ?? 0)).map((r) => ({ from: r.from, to: r.to }))
  return out
}

/** A new range for a day: after its last one (an hour's gap, four hours long), or 09:00–17:00 on an empty day. Null when the day is full. */
export function nextRange(ranges: readonly TimeRange[]): TimeRange | null {
  if (ranges.length >= MAX_RANGES) return null
  if (!ranges.length) return { from: '09:00', to: '17:00' }
  const last = Math.max(...ranges.map((r) => toMinutes(r.to) ?? 0))
  const from = Math.min(last + 60, 1410)
  if (last >= 1410) return null
  return { from: fromMinutes(from), to: fromMinutes(Math.min(from + 240, 1440)) }
}

/** One day's hours on every day that is open (or on all seven when `all`). */
export function copyDay(week: WeekHours, from: Weekday, all = true): WeekHours {
  const out = toWeek(week)
  for (const d of WEEKDAYS) if (d !== from && (all || out[d].length)) out[d] = week[from].map((r) => ({ ...r }))
  return out
}

/** How many other days "copy to all days" would change (0: they all hold the same hours already). */
export function copyChanges(week: WeekHours, from: Weekday): number {
  const same = (a: WeekHours[Weekday], b: WeekHours[Weekday]) => a.length === b.length && a.every((r, i) => r.from === b[i]!.from && r.to === b[i]!.to)
  return WEEKDAYS.filter((d) => d !== from && !same(week[d], week[from])).length
}

/** Is `minutes` of weekday `day` inside the week's hours? (For the preview while editing; the API's `open_now` is the truth.) */
export function openAt(week: WeekHours, day: Weekday, minutes: number): boolean {
  return week[day].some((r) => {
    const a = toMinutes(r.from)
    const b = toMinutes(r.to)
    return a !== null && b !== null && minutes >= a && minutes < b
  })
}

/** The weekday and minute of the day it is now in a time zone. */
export function zoneNow(timeZone: string, now: Date = new Date()): { day: Weekday; minutes: number; date: string } {
  const KEYS: Record<string, Weekday> = { Sat: 'sat', Sun: 'sun', Mon: 'mon', Tue: 'tue', Wed: 'wed', Thu: 'thu', Fri: 'fri' }
  let parts: Intl.DateTimeFormatPart[]
  try {
    parts = new Intl.DateTimeFormat('en-US', { timeZone, weekday: 'short', hour: '2-digit', minute: '2-digit', year: 'numeric', month: '2-digit', day: '2-digit', hourCycle: 'h23' }).formatToParts(now)
  } catch {
    parts = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', weekday: 'short', hour: '2-digit', minute: '2-digit', year: 'numeric', month: '2-digit', day: '2-digit', hourCycle: 'h23' }).formatToParts(now)
  }
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? ''
  return { day: KEYS[get('weekday')] ?? 'sat', minutes: Number(get('hour')) * 60 + Number(get('minute')), date: `${get('year')}-${get('month')}-${get('day')}` }
}

/**
 * Open or closed right now, from what is on screen (so the chip follows the editor before saving): always open with
 * hours off; closed on a closure day; else the week's ranges.
 */
export function openNow(enabled: boolean, week: WeekHours, closures: readonly Closure[], timeZone: string, now: Date = new Date()): boolean {
  if (!enabled) return true
  const at = zoneNow(timeZone, now)
  if (closures.some((c) => !!c.from && c.from <= at.date && at.date <= (c.to || c.from))) return false
  return openAt(week, at.day, at.minutes)
}

export type ClosureError = 'from' | 'order' | 'name'
const DAY = /^\d{4}-\d{2}-\d{2}$/

/** What is wrong with each closure: no first day, a last day before the first, a name over 80 characters. */
export function closureErrors(list: readonly Closure[]): (ClosureError | null)[] {
  return list.map((c) => {
    if (!DAY.test(c.from ?? '')) return 'from'
    if (c.to && (!DAY.test(c.to) || c.to < c.from)) return 'order'
    if ([...(c.name ?? '')].length > 80) return 'name'
    return null
  })
}

/** What is sent: first day first, an empty last day or name left out. */
export function cleanClosures(list: readonly Closure[]): Closure[] {
  return [...list]
    .sort((a, b) => a.from.localeCompare(b.from))
    .map((c) => ({ from: c.from, ...(c.to && c.to !== c.from ? { to: c.to } : {}), name: c.name?.trim() || null }))
}

/** Closures that are over (their last day is before today in the workspace's zone) can be hidden from the list. */
export const closurePast = (c: Closure, today: string): boolean => (c.to || c.from) < today

/**
 * A whole number typed in a field: `null` for an empty field (the option is off), the number when it is within
 * `min`…`max`, or `'invalid'`. Arabic-Indic digits are read too.
 */
export function wholeNumber(text: string | number | null | undefined, min: number, max: number): number | null | 'invalid' {
  const s = String(text ?? '').trim().replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
  if (!s) return null
  if (!/^\d+$/.test(s)) return 'invalid'
  const n = Number(s)
  return n >= min && n <= max ? n : 'invalid'
}

/** A response target is kept in minutes and typed in minutes or hours: 90 → { value: 90, unit: 'minutes' }, 120 → { value: 2, unit: 'hours' }. */
export function splitMinutes(minutes: number | null | undefined): { value: string; unit: 'minutes' | 'hours' } {
  if (!minutes) return { value: '', unit: 'minutes' }
  return minutes % 60 === 0 ? { value: String(minutes / 60), unit: 'hours' } : { value: String(minutes), unit: 'minutes' }
}

/** The minutes of a typed target (at most a week, the API's limit), `null` when empty, `'invalid'` otherwise. */
export function joinMinutes(value: string, unit: 'minutes' | 'hours'): number | null | 'invalid' {
  const n = wholeNumber(value, 1, unit === 'hours' ? 168 : 10080)
  return typeof n === 'number' ? n * (unit === 'hours' ? 60 : 1) : n
}

/** An automatic message that is on needs a text in at least one language (each at most 1,000 characters). */
export function messageError(enabled: boolean, text: { ar?: string | null; en?: string | null }): 'empty' | 'long' | null {
  const ar = (text.ar ?? '').trim()
  const en = (text.en ?? '').trim()
  if ([...ar].length > 1000 || [...en].length > 1000) return 'long'
  return enabled && !ar && !en ? 'empty' : null
}

export type AgentStatusValue = 'online' | 'away' | 'offline'

/** How full an agent is: open conversations against their capacity (null: no limit). */
export function loadOf(open: number, capacity: number | null | undefined): { ratio: number | null; full: boolean } {
  if (!capacity) return { ratio: null, full: false }
  return { ratio: Math.min(1, open / capacity), full: open >= capacity }
}

/**
 * An agent's row after `agent.status_changed` (#553): the new status, and the load the event carries (their open
 * conversations and the capacity that applies to them: their own or the workspace's default), so the panel needs no
 * refetch. An event from an older API (no load) changes the status only.
 */
export function applyAgentEvent<A extends { status: string; status_source?: string; status_changed_at?: string | null; open_conversations: number; effective_capacity?: number | null }>(
  agent: A,
  e: { status: A['status']; source: 'manual' | 'auto'; at: string; open_count?: unknown; capacity?: unknown },
): A {
  const count = typeof e.open_count === 'number' && Number.isInteger(e.open_count) && e.open_count >= 0 ? e.open_count : null
  const capacity = e.capacity === null || (typeof e.capacity === 'number' && Number.isInteger(e.capacity) && e.capacity > 0) ? (e.capacity as number | null) : undefined
  return {
    ...agent,
    status: e.status,
    status_source: e.source,
    status_changed_at: e.at,
    ...(count !== null ? { open_conversations: count } : {}),
    ...(capacity !== undefined ? { effective_capacity: capacity } : {}),
  }
}

/** The team panel's order: online first, then away, then offline; the busiest first within each; then by name. */
export function sortAgents<A extends { status: string; open_conversations: number; name?: string | null }>(agents: readonly A[]): A[] {
  const rank = (s: string) => (s === 'online' ? 0 : s === 'away' ? 1 : 2)
  return [...agents].sort((a, b) => rank(a.status) - rank(b.status) || b.open_conversations - a.open_conversations || (a.name ?? '').localeCompare(b.name ?? ''))
}
