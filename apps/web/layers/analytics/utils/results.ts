/** Formatting for the pilot results (tested in tests/unit/results.spec.ts). Numbers go through the shared formatters. */
import { formatDuration, formatNumber, formatPercent } from '../../ui/utils/format'

export type Metric = 'confirmation' | 'cancellation' | 'refusal'

/** For which metrics a drop is good news. */
const LOWER_IS_BETTER: Record<Metric, boolean> = { confirmation: false, cancellation: true, refusal: true }

/** 0.3333 → "33.3%" (Western digits in Arabic too); null → "—" (nothing to measure yet). */
export function pct(v: number | null | undefined, locale = 'en'): string {
  return formatPercent(v, locale)
}

/** A change in percentage points, and whether it is good news for this metric. */
export function change(points: number | null | undefined, metric: Metric, locale = 'en'): { text: string; tone: 'success' | 'danger' | 'neutral'; sign: 1 | -1 | 0 } {
  if (points === null || points === undefined) return { text: '—', tone: 'neutral', sign: 0 }
  const sign = points > 0 ? 1 : points < 0 ? -1 : 0
  const good = sign === 0 ? null : (sign < 0) === LOWER_IS_BETTER[metric]
  return {
    text: `${sign > 0 ? '+' : sign < 0 ? '−' : ''}${formatNumber(Math.abs(points), locale, { maximumFractionDigits: 1 })}`,
    tone: good === null ? 'neutral' : good ? 'success' : 'danger',
    sign,
  }
}

/** 90 → "1 h 30 min", 12.5 → "13 min"; null → "—". Units come from the caller's i18n. */
export function duration(minutes: number | null | undefined, units: { h: string; min: string }, locale = 'en'): string {
  return formatDuration(minutes, locale, units)
}

/** The last `days` days up to now, for GET /team/response-times (`from`, `to`; at most 92 days). */
export function responsePeriod(days: number, now: Date = new Date()): { from: string; to: string } {
  const span = Math.min(92, Math.max(1, Math.round(days)))
  return { from: new Date(now.getTime() - span * 86_400_000).toISOString(), to: now.toISOString() }
}

/** Seconds as "45 s", "13 min", "1 h 30 min"; null → "—". */
export function secondsLabel(seconds: number | null | undefined, units: { h: string; min: string; s: string }, locale = 'en'): string {
  if (seconds === null || seconds === undefined) return '—'
  if (seconds < 60) return `${formatNumber(Math.max(0, Math.round(seconds)), locale, { maximumFractionDigits: 0 })} ${units.s}`
  return formatDuration(seconds / 60, locale, units)
}
