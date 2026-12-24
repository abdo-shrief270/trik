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

/** Under this many orders (or parcels) a rate, a change or a ranking says more about chance than about the shop. */
export const MIN_SAMPLE = 10

/**
 * Two rates (0 to 1) as a change in percentage points, to one decimal. Null when either period has nothing to measure, or
 * too little of it: `sizes` is what each rate was measured on (1 refusal of 1 parcel is not "100 points worse").
 */
export function pointsDelta(now: number | null | undefined, before: number | null | undefined, lowerIsBetter: boolean | null = false, sizes?: readonly [number, number]): Delta | null {
  if (now == null || before == null || sizes?.some((n) => n < MIN_SAMPLE)) return null
  return judge(Math.round((now - before) * 1000) / 10, lowerIsBetter)
}

/**
 * Two amounts as a relative change (0.18 is 18% more). Null when there is no earlier amount to compare with, when it was not
 * positive or below `min` (3 orders after 1 is not news), when the amount turned into a loss, or when it grew more than
 * tenfold: a percentage of next to nothing.
 */
export function relativeDelta(now: number | null | undefined, before: number | null | undefined, lowerIsBetter: boolean | null = false, min = 0): Delta | null {
  if (now == null || before == null || before <= 0 || before < min || now < 0 || now > before * 10) return null
  return judge(Math.round(((now - before) / before) * 1000) / 1000, lowerIsBetter)
}

/** Two amounts as a plain difference. */
export function amountDelta(now: number | null | undefined, before: number | null | undefined, lowerIsBetter: boolean | null = false): Delta | null {
  return now == null || before == null ? null : judge(now - before, lowerIsBetter)
}

export interface Share { hit: number; of: number }
/**
 * Is the first share really higher than the second, or could it be chance? A two-proportion test: `z` 1.28 is about 9 in 10
 * sure, 1.64 about 19 in 20. 9 of 10 against 8 of 10 is chance; 900 of 1,000 against 800 of 1,000 is not.
 */
export function clearlyHigher(a: Share, b: Share, z = 1.28): boolean {
  if (a.of <= 0 || b.of <= 0) return false
  const all = (a.hit + b.hit) / (a.of + b.of)
  const error = Math.sqrt(all * (1 - all) * (1 / a.of + 1 / b.of))
  return error > 0 && (a.hit / a.of - b.hit / b.of) / error >= z
}

/** The row with the highest (or lowest) value among those with enough orders to mean something. Null when fewer than two have: the highest of one is no finding. */
export function extreme<T>(rows: readonly T[], value: (row: T) => number | null, size: (row: T) => number, minSize = MIN_SAMPLE, direction: 'max' | 'min' = 'max'): { row: T; value: number } | null {
  let best: { row: T; value: number } | null = null
  let measured = 0
  for (const row of rows) {
    const v = value(row)
    if (v === null || size(row) < minSize) continue
    measured++
    if (!best || (direction === 'max' ? v > best.value : v < best.value)) best = { row, value: v }
  }
  return measured > 1 ? best : null
}

/**
 * Orders that would have been refused at the old rate, and how many of those were not. Null unless refusals clearly went
 * down: enough orders reached the door before and after, and the difference is more than chance.
 */
export function savedRefusals(before: { delivered: number; refused: number }, after: { delivered: number; refused: number }): { reached: number; expected: number; saved: number } | null {
  const reached = after.delivered + after.refused
  const was = before.delivered + before.refused
  if (reached < 2 * MIN_SAMPLE || was < 2 * MIN_SAMPLE || !clearlyHigher({ hit: before.refused, of: was }, { hit: after.refused, of: reached }, 1.64)) return null
  const expected = Math.round((before.refused / was) * reached)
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
  other_currencies?: { currency: string; cod_collected: number; fees: number }[]
}
export interface CourierPlace {
  key: string; governorate: string | null; area: string | null; shipments: number; delivered: number; refused: number; cells: Record<string, CourierRow>
  /** The courier that delivers clearly better here than the next one, and by how many points. */
  best: { provider: string; rate: number; lead: number } | null
  /** Why nobody is named: too few finished parcels, one courier with nobody to compare with, or no clear difference. */
  unclear: 'few' | 'alone' | 'same' | null
}

/** Fewer finished parcels than this do not name a best courier: the least Trik's own suggestion needs too (COURIERS_SUGGEST_MIN_SHIPMENTS). */
export const MIN_FINISHED = 20
const finished = (r: CourierRow): Share => ({ hit: r.delivered, of: r.delivered + r.refused })

/** The scorecard's rows as one line per place with a cell per courier, busiest place first, and the best courier there when the parcels show one. */
export function courierPlaces(rows: readonly CourierRow[]): CourierPlace[] {
  const places = new Map<string, CourierPlace>()
  for (const r of rows) {
    const key = `${r.governorate ?? ''}|${r.area ?? ''}`
    const p = places.get(key) ?? { key, governorate: r.governorate ?? null, area: r.area ?? null, shipments: 0, delivered: 0, refused: 0, cells: {}, best: null, unclear: null }
    p.shipments += r.shipments
    p.delivered += r.delivered
    p.refused += r.refused
    p.cells[r.provider] = r
    places.set(key, p)
  }
  for (const p of places.values()) {
    const ranked = Object.values(p.cells).filter((c) => c.delivery_rate != null && finished(c).of >= MIN_FINISHED).sort((a, b) => b.delivery_rate! - a.delivery_rate!)
    const [first, second] = ranked
    if (!first) p.unclear = 'few'
    else if (!second) p.unclear = Object.keys(p.cells).length > 1 ? 'few' : 'alone'
    else if (!clearlyHigher(finished(first), finished(second))) p.unclear = 'same'
    else p.best = { provider: first.provider, rate: first.delivery_rate!, lead: Math.round((first.delivery_rate! - second.delivery_rate!) * 1000) / 10 }
  }
  return [...places.values()].sort((a, b) => b.shipments - a.shipments || a.key.localeCompare(b.key))
}

/** Everything the couriers did together. Averages are weighted by the parcels they were measured on. */
export function courierTotals(rows: readonly CourierRow[]) {
  const sum = (f: (r: CourierRow) => number | undefined) => rows.reduce((n, r) => n + (f(r) ?? 0), 0)
  // days were measured on delivered parcels, attempts on every finished one
  const weighted = (value: (r: CourierRow) => number | null | undefined, on: (r: CourierRow) => number) => {
    const known = rows.filter((r) => value(r) != null && on(r) > 0)
    const weight = known.reduce((n, r) => n + on(r), 0)
    return weight ? known.reduce((n, r) => n + value(r)! * on(r), 0) / weight : null
  }
  const delivered = sum((r) => r.delivered)
  const refused = sum((r) => r.refused)
  return {
    shipments: sum((r) => r.shipments), inTransit: sum((r) => r.in_transit), delivered, refused, rate: delivered + refused ? delivered / (delivered + refused) : null,
    days: weighted((r) => r.avg_days_to_deliver, (r) => r.delivered), attempts: weighted((r) => r.avg_attempts, (r) => finished(r).of), collected: sum((r) => r.cod_collected), fees: sum((r) => r.fees),
  }
}

/** What couriers settled in currencies that aren't the shop's, one line each: two currencies are never added. */
export function otherCurrencies(rows: readonly Pick<CourierRow, 'other_currencies'>[]): { currency: string; cod_collected: number; fees: number }[] {
  const all = new Map<string, { currency: string; cod_collected: number; fees: number }>()
  for (const o of rows.flatMap((r) => r.other_currencies ?? [])) {
    const sum = all.get(o.currency) ?? { currency: o.currency, cod_collected: 0, fees: 0 }
    all.set(o.currency, { currency: o.currency, cod_collected: sum.cod_collected + o.cod_collected, fees: sum.fees + o.fees })
  }
  return [...all.values()].sort((a, b) => a.currency.localeCompare(b.currency))
}

/** The five steps of the delivery-rate map: under 70, 70 to 74, 75 to 79, 80 to 84, 85 and up. */
export const HEAT_STEPS = [0.7, 0.75, 0.8, 0.85] as const
export const heatStep = (rate: number): number => HEAT_STEPS.filter((s) => Math.round(rate * 100) / 100 >= s).length

// ---------------------------------------------------------------------------------------------------------------
// Ads
// ---------------------------------------------------------------------------------------------------------------

export interface AdRow { conversations: number; orders: number; delivered_orders: number; delivered_revenue: number; spend: number; spend_complete: boolean }
/**
 * Ads and posts together. What a pound of ads brought back, and what an order or a conversation cost, come from the ads that
 * have a spend: a post that sold for free, or an ad whose spend was never imported, would make every ad look cheaper.
 */
export function adTotals(rows: readonly AdRow[]) {
  const over = (list: readonly AdRow[]) => (f: (r: AdRow) => number) => list.reduce((n, r) => n + f(r), 0)
  const sum = over(rows)
  const paid = over(rows.filter((r) => r.spend > 0))
  const spend = sum((r) => r.spend)
  const paidRevenue = paid((r) => r.delivered_revenue)
  const delivered = paid((r) => r.delivered_orders)
  const conversations = paid((r) => r.conversations)
  return {
    conversations: sum((r) => r.conversations), orders: sum((r) => r.orders), delivered: sum((r) => r.delivered_orders), revenue: sum((r) => r.delivered_revenue), paidRevenue, spend, complete: rows.every((r) => r.spend_complete),
    roas: spend > 0 ? paidRevenue / spend : null, perDelivered: spend > 0 && delivered > 0 ? Math.round(spend / delivered) : null, perConversation: spend > 0 && conversations > 0 ? Math.round(spend / conversations) : null,
  }
}

/**
 * An ad that costs more than it sells, when that is sure: its spend is complete, enough people wrote because of it, and even
 * if every order it brought were delivered (at the value of the ones that were) it would not earn its spend back. An ad
 * from yesterday whose parcels are still on the road is not a failure.
 */
export function losingAd(a: AdRow): boolean {
  if (a.spend <= 0 || !a.spend_complete || a.conversations < 2 * MIN_SAMPLE) return false
  if (!a.orders) return true
  return a.delivered_orders > 0 && (a.delivered_revenue / a.delivered_orders) * a.orders < a.spend
}

/** Only an https link may be opened from an ad (the API says so too; a bad one is not a link). */
export const safeHttps = (url: string | null | undefined): string | undefined => (url && /^https:\/\/[^\s]+$/i.test(url) ? url : undefined)

/** Days whose spend waits for an exchange rate: [currency, day], newest first, once each. */
export function missingRates(rows: readonly { currency: string; day: string; spend_converted: number | null }[]): { currency: string; day: string }[] {
  const seen = new Map<string, { currency: string; day: string }>()
  for (const r of rows) if (r.spend_converted === null) seen.set(`${r.day} ${r.currency}`, { currency: r.currency, day: r.day })
  return [...seen.values()].sort((a, b) => b.day.localeCompare(a.day) || a.currency.localeCompare(b.currency))
}

// ---------------------------------------------------------------------------------------------------------------
// Days
// ---------------------------------------------------------------------------------------------------------------

/**
 * Every day of a period, with its row or without: the API leaves out days on which nothing happened, and a chart that skips
 * them draws two weeks apart as neighbours.
 */
export function everyDay<T>(range: { from: string; to: string }, rows: readonly T[], dayOf: (row: T) => string): { date: string; row: T | null }[] {
  const byDay = new Map(rows.map((r) => [dayOf(r), r]))
  const out: { date: string; row: T | null }[] = []
  const end = Date.parse(`${range.to}T00:00:00Z`)
  for (let at = Date.parse(`${range.from}T00:00:00Z`); at <= end && out.length < 400; at += 86_400_000) {
    const date = new Date(at).toISOString().slice(0, 10)
    out.push({ date, row: byDay.get(date) ?? null })
  }
  return out
}
