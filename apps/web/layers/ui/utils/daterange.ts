/**
 * Pure date logic of UiDateRange (tested in tests/unit/daterange.spec.ts). Days are "YYYY-MM-DD" strings, as the
 * API takes them; the maths runs on UTC dates so no time zone or daylight-saving change can move a day.
 */
import { intlLocale } from './format'

export interface DateRange { from: string; to: string }
export type DatePreset = 'today' | 'yesterday' | 'last7' | 'last30' | 'last90' | 'thisMonth' | 'lastMonth'
export const DATE_PRESETS: readonly DatePreset[] = ['today', 'yesterday', 'last7', 'last30', 'thisMonth', 'lastMonth']

const pad = (n: number) => String(n).padStart(2, '0')
const toUtc = (day: string) => { const [y, m, d] = day.split('-').map(Number); return new Date(Date.UTC(y!, m! - 1, d!)) }
const fromUtc = (d: Date) => `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`

export const isDay = (v: unknown): v is string => typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v) && fromUtc(toUtc(v)) === v

export function addDays(day: string, n: number): string {
  const d = toUtc(day)
  d.setUTCDate(d.getUTCDate() + n)
  return fromUtc(d)
}

/** The first day of the month `n` months from the month of `day`. */
export function addMonths(day: string, n: number): string {
  const d = toUtc(day)
  return fromUtc(new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + n, 1)))
}

export const monthStart = (day: string): string => `${day.slice(0, 7)}-01`
export const monthEnd = (day: string): string => addDays(addMonths(day, 1), -1)

/** How many days a range covers, both ends included. */
export function rangeDays(range: DateRange): number {
  return Math.round((toUtc(range.to).getTime() - toUtc(range.from).getTime()) / 86_400_000) + 1
}

/** A range whose ends are in order, whatever order they were picked in. */
export function orderRange(a: string, b: string): DateRange {
  return a <= b ? { from: a, to: b } : { from: b, to: a }
}

/** `last90` is not among the usual ones above: a page that needs it names its presets (the reports). */
export const REPORT_PRESETS: readonly DatePreset[] = ['today', 'yesterday', 'last7', 'last30', 'last90', 'thisMonth', 'lastMonth']

/** The range of a preset, counted back from `today` (a "YYYY-MM-DD" in the workspace's time zone: `todayIn()`). */
export function presetRange(preset: DatePreset, today: string): DateRange {
  switch (preset) {
    case 'today': return { from: today, to: today }
    case 'yesterday': return { from: addDays(today, -1), to: addDays(today, -1) }
    case 'last7': return { from: addDays(today, -6), to: today }
    case 'last30': return { from: addDays(today, -29), to: today }
    case 'last90': return { from: addDays(today, -89), to: today }
    case 'thisMonth': return { from: monthStart(today), to: today }
    case 'lastMonth': { const first = addMonths(today, -1); return { from: first, to: monthEnd(first) } }
  }
}

/** The preset a range is, if any (so the chip can say "Last 7 days" instead of two dates). */
export function matchPreset(range: DateRange | null | undefined, today: string, presets: readonly DatePreset[] = DATE_PRESETS): DatePreset | null {
  if (!range) return null
  return presets.find((p) => { const r = presetRange(p, today); return r.from === range.from && r.to === range.to }) ?? null
}

/** The same number of days just before a range ("compare with the 7 days before"). */
export function previousRange(range: DateRange): DateRange {
  const n = rangeDays(range)
  return { from: addDays(range.from, -n), to: addDays(range.from, -1) }
}

/** The days that move with the calendar, as the API names them (`placed`): a saved "today" is today, not the day it was saved on. */
export const PLACED = ['today', 'yesterday', 'last_7_days'] as const
export type PlacedName = (typeof PLACED)[number]
export const isPlaced = (v: unknown): v is PlacedName => typeof v === 'string' && (PLACED as readonly string[]).includes(v)
const PLACED_PRESET: Readonly<Record<PlacedName, DatePreset>> = { today: 'today', yesterday: 'yesterday', last_7_days: 'last7' }
/** When something was placed: one of those, or a range of days, or neither. */
export interface PlacedDays { placed: PlacedName | null; from: string | null; to: string | null }
export const placedRange = (p: PlacedDays, today: string): DateRange | null => (p.placed ? presetRange(PLACED_PRESET[p.placed], today) : p.from && p.to ? { from: p.from, to: p.to } : null)
/** A picked range as the days that move, when it is one of them today. */
export function placedDays(range: DateRange | null | undefined, today: string): PlacedDays {
  const placed = PLACED.find((p) => { const r = presetRange(PLACED_PRESET[p], today); return r.from === range?.from && r.to === range.to }) ?? null
  return { placed, from: placed ? null : range?.from ?? null, to: placed ? null : range?.to ?? null }
}

/**
 * The weeks of a month for a calendar: rows of 7 cells, `null` where the week holds a day of another month.
 * `weekStart`: 0 Sunday … 6 Saturday (Egypt's week starts on Saturday).
 */
export function monthGrid(month: string, weekStart = 6): (string | null)[][] {
  const first = toUtc(monthStart(month))
  const days = toUtc(monthEnd(month)).getUTCDate()
  const lead = (first.getUTCDay() - weekStart + 7) % 7
  const cells: (string | null)[] = [...Array<null>(lead).fill(null), ...Array.from({ length: days }, (_, i) => `${month.slice(0, 7)}-${pad(i + 1)}`)]
  while (cells.length % 7) cells.push(null)
  return Array.from({ length: cells.length / 7 }, (_, w) => cells.slice(w * 7, w * 7 + 7))
}

/** Where a day sits in a range being shown: an end, inside, or outside. */
export function dayInRange(day: string, range: DateRange | null): 'from' | 'to' | 'both' | 'inside' | null {
  if (!range) return null
  if (day === range.from && day === range.to) return 'both'
  if (day === range.from) return 'from'
  if (day === range.to) return 'to'
  return day > range.from && day < range.to ? 'inside' : null
}

/** The day the keyboard moves to from `day` for a key (arrows mirrored in RTL), or null when the key is not ours. */
export function dayForKey(day: string, key: string, rtl: boolean): string | null {
  const next = rtl ? 'ArrowLeft' : 'ArrowRight'
  const prev = rtl ? 'ArrowRight' : 'ArrowLeft'
  if (key === next) return addDays(day, 1)
  if (key === prev) return addDays(day, -1)
  if (key === 'ArrowDown') return addDays(day, 7)
  if (key === 'ArrowUp') return addDays(day, -7)
  if (key === 'PageDown') return addDays(addMonths(day, 1), Math.min(toUtc(day).getUTCDate(), toUtc(monthEnd(addMonths(day, 1))).getUTCDate()) - 1)
  if (key === 'PageUp') return addDays(addMonths(day, -1), Math.min(toUtc(day).getUTCDate(), toUtc(monthEnd(addMonths(day, -1))).getUTCDate()) - 1)
  return null
}

/** Keep a day inside optional bounds. */
export function clampDay(day: string, min?: string, max?: string): string {
  if (min && day < min) return min
  return max && day > max ? max : day
}

/** "December 2026" for a calendar's heading, in the UI language with Western digits. */
export function monthLabel(month: string, locale: string): string {
  return new Intl.DateTimeFormat(intlLocale(locale), { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(toUtc(monthStart(month)))
}

/** The seven weekday names of a calendar's head, from `weekStart`: `short` for the cell, `long` for screen readers. */
export function weekdayLabels(locale: string, weekStart = 6): { short: string; long: string }[] {
  const short = new Intl.DateTimeFormat(intlLocale(locale), { weekday: locale === 'ar' ? 'narrow' : 'short', timeZone: 'UTC' })
  const long = new Intl.DateTimeFormat(intlLocale(locale), { weekday: 'long', timeZone: 'UTC' })
  // 2023-01-01 was a Sunday
  return Array.from({ length: 7 }, (_, i) => { const d = new Date(Date.UTC(2023, 0, 1 + ((weekStart + i) % 7))); return { short: short.format(d).slice(0, 2), long: long.format(d) } })
}

/** "16 Dec to 22 Dec 2026" parts for the footer and the chip: the full date of a day, for labels. */
export function calendarDayLabel(day: string, locale: string, style: 'short' | 'medium' | 'full' = 'medium'): string {
  const options: Intl.DateTimeFormatOptions = style === 'short' ? { day: 'numeric', month: 'short' } : style === 'full' ? { dateStyle: 'full' } : { day: 'numeric', month: 'short', year: 'numeric' }
  return new Intl.DateTimeFormat(intlLocale(locale), { ...options, timeZone: 'UTC' }).format(toUtc(day))
}
