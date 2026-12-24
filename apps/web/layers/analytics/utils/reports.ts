/**
 * Pure logic of the reports and message-cost screens (#140–#145, #133–#136): the date range in the workspace's time
 * zone, money in millionths of a USD, the funnel's steps, the budget meter. Tested in tests/unit/reports.spec.ts.
 */
import type { components } from '~/types/api'
import { formatMoney, intlLocale, todayIn } from '../../ui/utils/format'

export type CostTotals = components['schemas']['CostTotals']
export type LocalCostEstimate = components['schemas']['LocalCostEstimate']
export type MessageCostMeter = components['schemas']['MessageCostMeter']
export type MessageCostBudget = components['schemas']['MessageCostBudget']
export type OrderFunnel = components['schemas']['OrderFunnel']
export type ReportSchedule = components['schemas']['ReportSchedule']

// ---------------------------------------------------------------------------------------------------------------
// The date range: days of the workspace's calendar, never the browser's
// ---------------------------------------------------------------------------------------------------------------

export const RANGE_PRESETS = ['today', '7d', '30d', '90d', 'month', 'custom'] as const
export type RangePreset = (typeof RANGE_PRESETS)[number]
export interface DayRange { from: string; to: string }

/** The API accepts a year at most. */
export const MAX_RANGE_DAYS = 366

/** Is this a real calendar day written YYYY-MM-DD (2026-02-30 is not)? */
export function isDay(day: unknown): day is string {
  if (typeof day !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(day)) return false
  const d = new Date(`${day}T00:00:00Z`)
  return !Number.isNaN(d.getTime()) && d.toISOString().slice(0, 10) === day
}

/** A day `days` later (earlier when negative). Calendar arithmetic: no clock, so no time zone and no DST can shift it. */
export function shiftDay(day: string, days: number): string {
  const d = new Date(`${day}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

/** How many days the range covers, both ends included. */
export function rangeDays(range: DayRange): number {
  return Math.round((Date.parse(`${range.to}T00:00:00Z`) - Date.parse(`${range.from}T00:00:00Z`)) / 86_400_000) + 1
}

/**
 * A preset as two days of the workspace's calendar. "Today" is the day it is now in `timeZone`: at 00:30 in Cairo it
 * is already tomorrow there while a browser in London, or a UTC clock, still says yesterday.
 */
export function presetRange(preset: Exclude<RangePreset, 'custom'>, timeZone: string, now: Date = new Date()): DayRange {
  const today = todayIn(timeZone, now)
  if (preset === 'today') return { from: today, to: today }
  if (preset === 'month') return { from: `${today.slice(0, 7)}-01`, to: today }
  return { from: shiftDay(today, -({ '7d': 6, '30d': 29, '90d': 89 }[preset])), to: today }
}

export type RangeProblem = 'missing' | 'invalid' | 'order' | 'future' | 'too-long'

/** Why a custom range can't be asked for (null: it can). `today` is the workspace's day. */
export function rangeProblem(from: string, to: string, today: string): RangeProblem | null {
  if (!from || !to) return 'missing'
  if (!isDay(from) || !isDay(to)) return 'invalid'
  if (from > to) return 'order'
  if (to > today) return 'future'
  if (rangeDays({ from, to }) > MAX_RANGE_DAYS) return 'too-long'
  return null
}

/** The range a report is asked for: the preset's, or the custom days when they are valid (else null: keep what is shown). */
export function resolveRange(state: { preset: RangePreset; from: string; to: string }, timeZone: string, now: Date = new Date()): DayRange | null {
  if (state.preset !== 'custom') return presetRange(state.preset, timeZone, now)
  return rangeProblem(state.from, state.to, todayIn(timeZone, now)) ? null : { from: state.from, to: state.to }
}

/** The days of a range that are over: without today, which isn't. Null for today alone. */
export function wholeDays(range: DayRange, today: string): DayRange | null {
  if (range.to < today) return range
  const to = shiftDay(today, -1)
  return range.from <= to ? { from: range.from, to } : null
}

/** A period in a page's address: `?period=7d`, or `?from=2026-12-01&to=2026-12-15`. The other form is taken out. */
export function rangeQuery(state: { preset: RangePreset; from: string; to: string }): { period?: string; from?: string; to?: string } {
  return state.preset === 'custom' ? { period: undefined, from: state.from, to: state.to } : { period: state.preset, from: undefined, to: undefined }
}

/** The period an address asks for, or null: none, or not one (the API's limits are checked when it is used). */
export function rangeFromQuery(query: Record<string, unknown>): { preset: RangePreset; from: string; to: string } | null {
  const { period, from, to } = query
  if (typeof period === 'string' && period !== 'custom' && (RANGE_PRESETS as readonly string[]).includes(period)) return { preset: period as RangePreset, from: '', to: '' }
  if (isDay(from) && isDay(to) && from <= to && rangeDays({ from, to }) <= MAX_RANGE_DAYS) return { preset: 'custom', from, to }
  return null
}

/** `trik-costs-2026-12-01-2026-12-15.csv` */
export function exportFilename(report: string, range: DayRange | null, today: string): string {
  return `trik-${report}-${range ? `${range.from}-${range.to}` : today}.csv`
}

// ---------------------------------------------------------------------------------------------------------------
// Money: Meta's prices are millionths of a USD; the pounds are an estimate
// ---------------------------------------------------------------------------------------------------------------

/**
 * "USD 12.40" from millionths of a USD. Under one dollar the cents are too coarse (a message costs USD 0.0036), so
 * up to four decimals show. null → "–".
 */
export function formatUsd(micros: number | null | undefined, locale: string): string {
  if (micros == null || !Number.isFinite(micros)) return '–'
  const small = micros !== 0 && Math.abs(micros) < 1_000_000
  return new Intl.NumberFormat(intlLocale(locale), {
    style: 'currency', currency: 'USD', currencyDisplay: 'code', minimumFractionDigits: 2, maximumFractionDigits: small ? 4 : 2,
  }).format(micros / 1_000_000)
}

/** The estimate in pounds ("EGP 620"), from the API's own conversion. */
export function formatLocalEstimate(local: Pick<LocalCostEstimate, 'amount_minor' | 'currency'> | null | undefined, locale: string): string {
  return local ? formatMoney({ amount: Math.round(local.amount_minor), currency: local.currency }, locale) : '–'
}

/** Millionths of a USD in pounds at the API's rate, for amounts the API sends without its own estimate (piastres). */
export function microsToLocalMinor(micros: number, ratePerUsd: number): number {
  return Math.round((micros / 1_000_000) * ratePerUsd * 100)
}

/** A share between 0 and 1, or null when there is nothing to divide by (shown as "–", never 0%). */
export function shareOf(n: number, total: number): number | null {
  return total > 0 ? Math.min(1, Math.max(0, n / total)) : null
}

/** The width of a bar: 0–100, and at least 2 for anything above zero so a small value is still visible. */
export function barWidth(value: number, max: number): number {
  if (!(value > 0) || !(max > 0)) return 0
  return Math.max(2, Math.min(100, Math.round((value / max) * 100)))
}

// ---------------------------------------------------------------------------------------------------------------
// Durations
// ---------------------------------------------------------------------------------------------------------------

/** Seconds as the one unit a person reads: "45 s", "12 min", "3.5 h", "2 d" (i18n `reports.duration.<unit>`). */
export function durationUnit(seconds: number | null | undefined): { unit: 's' | 'min' | 'h' | 'd'; n: number } | null {
  if (seconds == null || !Number.isFinite(seconds) || seconds < 0) return null
  if (seconds < 60) return { unit: 's', n: Math.round(seconds) }
  if (seconds < 3600) return { unit: 'min', n: Math.round(seconds / 60) }
  if (seconds < 86_400) return { unit: 'h', n: Math.round(seconds / 360) / 10 }
  return { unit: 'd', n: Math.round(seconds / 8640) / 10 }
}

// ---------------------------------------------------------------------------------------------------------------
// The order funnel
// ---------------------------------------------------------------------------------------------------------------

export const FUNNEL_STAGES = ['placed', 'contacted', 'confirmed', 'shipped', 'delivered'] as const
export type FunnelStage = (typeof FUNNEL_STAGES)[number]
export interface FunnelStep { id: FunnelStage; count: number; ofPlaced: number | null; lost: number }

/**
 * placed → contacted → confirmed → shipped → delivered, each with its share of the orders placed and how many did
 * not make it from the step before. Refused and cancelled are where they went (shown beside, not as steps).
 */
export function funnelSteps(stages: OrderFunnel['stages']): FunnelStep[] {
  return FUNNEL_STAGES.map((id, i) => {
    const count = stages[id] ?? 0
    const before = i === 0 ? count : stages[FUNNEL_STAGES[i - 1]!] ?? 0
    return { id, count, ofPlaced: shareOf(count, stages.placed ?? 0), lost: Math.max(0, before - count) }
  })
}

// ---------------------------------------------------------------------------------------------------------------
// The budget meter
// ---------------------------------------------------------------------------------------------------------------

export type MeterTone = 'default' | 'warning' | 'danger'

/** Calm until 80% of the budget, amber from there, red at 100%: the levels the alerts go out at. */
export function meterTone(percent: number | null | undefined): MeterTone {
  if (percent == null) return 'default'
  return percent >= 100 ? 'danger' : percent >= 80 ? 'warning' : 'default'
}

/** Spent out of a limit as 0–100 for the bar (a budget passed stays full), null without a limit. */
export function spentPercent(spentMicros: number, limitMicros: number | null | undefined): number | null {
  if (limitMicros == null) return null
  if (limitMicros <= 0) return spentMicros > 0 ? 100 : 0
  return Math.min(100, Math.floor((spentMicros / limitMicros) * 100))
}

/** The alert levels (50, 80, 100) already sent this month for a scope (`total` or a category). */
export function alertsSent(budget: Pick<MessageCostBudget, 'alerts'> | null | undefined, scope = 'total'): number[] {
  return [...new Set((budget?.alerts ?? []).filter((a) => a.scope === scope).map((a) => a.level as number))].sort((a, b) => a - b)
}

// ---------------------------------------------------------------------------------------------------------------
// Scheduled reports
// ---------------------------------------------------------------------------------------------------------------

export const SCHEDULE_REPORTS = ['dashboard', 'funnel', 'agents', 'campaigns', 'costs'] as const
export const SCHEDULE_FREQUENCIES = ['weekly', 'monthly'] as const
export const MAX_SCHEDULES = 20
export type ScheduleProblem = 'recipients'

/** A scheduled report needs somebody to go to. */
export function scheduleProblems(form: { recipients: readonly string[] }): ScheduleProblem[] {
  return form.recipients.length ? [] : ['recipients']
}

/** Is this the digest unsubscribe link's query (the three parts the API signs)? */
export function unsubscribeQuery(query: Record<string, unknown>): { u: string; w: string; signature: string } | null {
  const one = (v: unknown) => (typeof v === 'string' ? v : '')
  const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i
  const [u, w, signature] = [one(query.u), one(query.w), one(query.signature)]
  return uuid.test(u) && uuid.test(w) && /^[0-9a-f]{16,128}$/i.test(signature) ? { u, w, signature } : null
}

/** A WhatsApp number as people know it: its label in Trik, else the business name, else the number itself. */
export function numberLabel(n: { label?: string | null; verified_name?: string | null; display_phone_number?: string | null } | null | undefined): string | null {
  return n?.label || n?.verified_name || n?.display_phone_number || null
}

/**
 * Is the period's (or a product's) profit a profit? Without the cost of a single product it is only the sales less the
 * other costs: "–" and a way to enter the costs, as for one order (NetProfit). A cost of 0 that was entered is a cost.
 */
export function profitKnown(n: { revenue: number; product_cost: number; estimated_orders: number }): boolean {
  return n.product_cost !== 0 || n.revenue <= 0 || n.estimated_orders === 0
}

/** The profit of the period before, to compare with: none when it had no product cost (its sales are not a profit). */
export function profitBefore(was: { revenue: number; product_cost: number; estimated_orders: number; profit: number } | null | undefined): number | null {
  return was && profitKnown(was) ? was.profit : null
}
