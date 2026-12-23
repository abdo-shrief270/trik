import type { Delta } from '../utils/charts'
import { durationUnit } from '../utils/reports'

export interface ReportDeltaText { text: string; sign: 1 | -1 | 0; tone: 'good' | 'bad' | 'flat' }

/** How the reports write numbers, in the person's language: Western digits, "–" where there is nothing to measure. */
export function useReportText() {
  const { t, locale } = useI18n()
  const { currency } = useWorkspaceSettings()
  const num = (n?: number | null, digits = 0) => (n == null ? '–' : formatNumber(n, locale.value, { maximumFractionDigits: digits }))
  const pct = (v?: number | null, digits = 1) => (v == null ? '–' : formatPercent(v, locale.value, digits))
  const money = (minor?: number | null, cur: string = currency.value) => (minor == null ? '–' : formatMoney({ amount: minor, currency: cur }, locale.value))
  /** Without the piastres, for a headline or a chart: the exact amount is in the table. */
  const round = (minor?: number | null, cur: string = currency.value) => (minor == null ? '–' : formatMoney({ amount: Math.round(minorToMajor(minor, cur)) * minorPerUnit(cur), currency: cur }, locale.value))
  const time = (seconds?: number | null) => {
    const d = durationUnit(seconds)
    return d ? t(`reports.duration.${d.unit}`, { n: num(d.n, 1) }) : '–'
  }
  const day = (d: string, style: 'short' | 'medium' = 'short') => formatDate(`${d}T12:00:00`, locale.value, style === 'medium' && locale.value === 'ar' ? 'long' : style)
  /** A name or a date inside a line of other words: its own direction never reorders the rest. */
  const isolate = (text: string) => `\u2068${text}\u2069`
  const count = (key: string, n: number) => t(`reports.count.${key}.${pluralForm(n, locale.value)}`, { n: num(n) })
  const delta = (d: Delta | null, text: (abs: number) => string): ReportDeltaText | null =>
    d ? { text: d.sign === 0 ? t('reports.compare.same') : text(Math.abs(d.value)), sign: d.sign, tone: d.good === null ? 'flat' : d.good ? 'good' : 'bad' } : null
  const points = (d: Delta | null) => delta(d, (n) => t('results.points', { n: num(n, 1) }))
  const share = (d: Delta | null) => delta(d, (n) => pct(n, 0))
  const amount = (d: Delta | null, cur?: string) => delta(d, (n) => round(n, cur))
  return { t, locale, currency, num, pct, money, round, time, day, count, isolate, delta, points, share, amount }
}
