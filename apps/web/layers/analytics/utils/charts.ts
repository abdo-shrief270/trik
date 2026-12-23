/**
 * Pure maths of the report charts and comparisons (tests/unit/reportCharts.spec.ts): the axis, what a change says, and which
 * rows deserve a sentence. No Vue, no formatting.
 */

/** A scale that starts at zero and ends on a round number: 8,100 → 0, 3,000, 6,000, 9,000. Negative values get their own ticks below zero. */
export function niceScale(values: readonly number[], steps = 3): { min: number; max: number; ticks: number[] } {
  const finite = values.filter((v) => Number.isFinite(v))
  const top = Math.max(0, ...finite)
  const bottom = Math.min(0, ...finite)
  if (top === 0 && bottom === 0) return { min: 0, max: 1, ticks: [0] }
  const raw = (top - bottom) / steps
  const power = 10 ** Math.floor(Math.log10(raw))
  const step = [1, 2, 2.5, 3, 5, 10].map((m) => m * power).find((s) => s >= raw * 0.999) ?? 10 * power
  const from = Math.floor(bottom / step + 1e-9)
  const to = Math.ceil(top / step - 1e-9)
  const ticks = Array.from({ length: to - from + 1 }, (_, i) => Number(((from + i) * step).toPrecision(12)))
  return { min: ticks[0]!, max: ticks[ticks.length - 1]!, ticks }
}

/** Which days get a label under the chart: the first, the last, and evenly between them, never two too close. */
export function axisDays(count: number, room: number): number[] {
  if (count <= 0) return []
  if (count === 1) return [0]
  const slots = Math.max(1, Math.min(room - 1, count - 1))
  const step = Math.ceil((count - 1) / slots)
  const picked = [0]
  for (let i = step; i < count - 1; i += step) if (count - 1 - i >= step * 0.75) picked.push(i)
  return [...picked, count - 1]
}

export type Sign = 1 | -1 | 0
export interface Delta { value: number; sign: Sign; good: boolean | null }
const signOf = (n: number): Sign => (n > 0 ? 1 : n < 0 ? -1 : 0)
const judge = (value: number, lowerIsBetter: boolean | null): Delta => {
  const sign = signOf(value)
  return { value, sign, good: sign === 0 || lowerIsBetter === null ? null : (sign < 0) === lowerIsBetter }
}

/** Two rates (0 to 1) as a change in percentage points, to one decimal. Null when either period has nothing to measure. */
export function pointsDelta(now: number | null | undefined, before: number | null | undefined, lowerIsBetter: boolean | null = false): Delta | null {
  if (now == null || before == null) return null
  return judge(Math.round((now - before) * 1000) / 10, lowerIsBetter)
}

/** Two amounts as a relative change (0.18 is 18% more). Null when there is no earlier amount to compare with, or it was not positive. */
export function relativeDelta(now: number | null | undefined, before: number | null | undefined, lowerIsBetter: boolean | null = false): Delta | null {
  if (now == null || before == null || before <= 0) return null
  return judge(Math.round(((now - before) / before) * 1000) / 1000, lowerIsBetter)
}

/** Two amounts as a plain difference. */
export function amountDelta(now: number | null | undefined, before: number | null | undefined, lowerIsBetter: boolean | null = false): Delta | null {
  return now == null || before == null ? null : judge(now - before, lowerIsBetter)
}

/** The row with the highest (or lowest) value among those with enough orders to mean something. */
export function extreme<T>(rows: readonly T[], value: (row: T) => number | null, size: (row: T) => number, minSize = 10, direction: 'max' | 'min' = 'max'): { row: T; value: number } | null {
  let best: { row: T; value: number } | null = null
  for (const row of rows) {
    const v = value(row)
    if (v === null || size(row) < minSize) continue
    if (!best || (direction === 'max' ? v > best.value : v < best.value)) best = { row, value: v }
  }
  return best
}

/** Orders that would have been refused at the old rate, and how many of those were not. Null unless refusals went down. */
export function savedRefusals(rateBefore: number | null | undefined, after: { delivered: number; refused: number }): { reached: number; expected: number; saved: number } | null {
  const reached = after.delivered + after.refused
  if (rateBefore == null || reached <= 0) return null
  const expected = Math.round(rateBefore * reached)
  const saved = expected - after.refused
  return saved > 0 ? { reached, expected, saved } : null
}

// ---------------------------------------------------------------------------------------------------------------
// Couriers
// ---------------------------------------------------------------------------------------------------------------

export interface CourierRow {
  provider: string
  governorate?: string | null
  area?: string | null
  shipments: number
  in_transit?: number
  delivered: number
  refused: number
  delivery_rate?: number | null
  avg_days_to_deliver?: number | null
  avg_attempts?: number | null
  avg_settlement_days?: number | null
  cod_collected?: number
  fees?: number
}
export interface CourierPlace { key: string; governorate: string | null; area: string | null; shipments: number; delivered: number; refused: number; cells: Record<string, CourierRow>; best: { provider: string; rate: number; lead: number | null } | null }

/** Fewer finished parcels than this say nothing about a courier in a place. */
export const MIN_FINISHED = 5

/** The scorecard's rows as one line per place with a cell per courier, busiest place first, and the best courier there. */
export function courierPlaces(rows: readonly CourierRow[]): CourierPlace[] {
  const places = new Map<string, CourierPlace>()
  for (const r of rows) {
    const key = `${r.governorate ?? ''}|${r.area ?? ''}`
    const p = places.get(key) ?? { key, governorate: r.governorate ?? null, area: r.area ?? null, shipments: 0, delivered: 0, refused: 0, cells: {}, best: null }
    p.shipments += r.shipments
    p.delivered += r.delivered
    p.refused += r.refused
    p.cells[r.provider] = r
    places.set(key, p)
  }
  for (const p of places.values()) {
    const ranked = Object.values(p.cells).filter((c) => c.delivery_rate != null && c.delivered + c.refused >= MIN_FINISHED).sort((a, b) => b.delivery_rate! - a.delivery_rate!)
    const [first, second] = ranked
    if (first) p.best = { provider: first.provider, rate: first.delivery_rate!, lead: second ? Math.round((first.delivery_rate! - second.delivery_rate!) * 1000) / 10 : null }
  }
  return [...places.values()].sort((a, b) => b.shipments - a.shipments || a.key.localeCompare(b.key))
}

/** Everything the couriers did together. Averages are weighted by the parcels they were measured on. */
export function courierTotals(rows: readonly CourierRow[]) {
  const sum = (f: (r: CourierRow) => number | undefined) => rows.reduce((n, r) => n + (f(r) ?? 0), 0)
  const weighted = (value: (r: CourierRow) => number | null | undefined) => {
    const known = rows.filter((r) => value(r) != null && r.delivered > 0)
    const weight = known.reduce((n, r) => n + r.delivered, 0)
    return weight ? known.reduce((n, r) => n + value(r)! * r.delivered, 0) / weight : null
  }
  const delivered = sum((r) => r.delivered)
  const refused = sum((r) => r.refused)
  return {
    shipments: sum((r) => r.shipments), inTransit: sum((r) => r.in_transit), delivered, refused, rate: delivered + refused ? delivered / (delivered + refused) : null,
    days: weighted((r) => r.avg_days_to_deliver), attempts: weighted((r) => r.avg_attempts), collected: sum((r) => r.cod_collected), fees: sum((r) => r.fees),
  }
}

/** The five steps of the delivery-rate map: under 70, 70 to 74, 75 to 79, 80 to 84, 85 and up. */
export const HEAT_STEPS = [0.7, 0.75, 0.8, 0.85] as const
export const heatStep = (rate: number): number => HEAT_STEPS.filter((s) => Math.round(rate * 100) / 100 >= s).length

// ---------------------------------------------------------------------------------------------------------------
// Ads
// ---------------------------------------------------------------------------------------------------------------

export interface AdRow { conversations: number; orders: number; delivered_orders: number; delivered_revenue: number; spend: number; spend_complete: boolean }
export function adTotals(rows: readonly AdRow[]) {
  const sum = (f: (r: AdRow) => number) => rows.reduce((n, r) => n + f(r), 0)
  const spend = sum((r) => r.spend)
  const revenue = sum((r) => r.delivered_revenue)
  const delivered = sum((r) => r.delivered_orders)
  const conversations = sum((r) => r.conversations)
  return {
    conversations, orders: sum((r) => r.orders), delivered, revenue, spend, complete: rows.every((r) => r.spend_complete),
    roas: spend > 0 ? revenue / spend : null, perDelivered: spend > 0 && delivered > 0 ? Math.round(spend / delivered) : null, perConversation: spend > 0 && conversations > 0 ? Math.round(spend / conversations) : null,
  }
}

/** Only an https link may be opened from an ad (the API says so too; a bad one is not a link). */
export const safeHttps = (url: string | null | undefined): string | undefined => (url && /^https:\/\/[^\s]+$/i.test(url) ? url : undefined)

/** Days whose spend waits for an exchange rate: [currency, day], newest first, once each. */
export function missingRates(rows: readonly { currency: string; day: string; spend_converted: number | null }[]): { currency: string; day: string }[] {
  const seen = new Map<string, { currency: string; day: string }>()
  for (const r of rows) if (r.spend_converted === null) seen.set(`${r.day} ${r.currency}`, { currency: r.currency, day: r.day })
  return [...seen.values()].sort((a, b) => b.day.localeCompare(a.day) || a.currency.localeCompare(b.currency))
}
