/**
 * Chat-style times for the seller app, on the shop's clock (`useShopClock`). Everything else (numbers, money, dates,
 * phones, order numbers) is in the shared kit: layers/ui/utils/format.ts.
 */
import { calendarDay, clockZone, formatTime, intlLocale as loc } from '../../layers/ui/utils/format'

/** 10:44 today, "Tue" this week, "28 Nov" before that. */
export function shortTime(iso: string | null | undefined, locale: string, now = new Date()): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const days = (now.getTime() - d.getTime()) / 86_400_000
  const opts: Intl.DateTimeFormatOptions = calendarDay(d) === calendarDay(now) ? { hour: '2-digit', minute: '2-digit' } : days < 6 ? { weekday: 'short' } : { day: 'numeric', month: 'short' }
  return new Intl.DateTimeFormat(loc(locale), { ...opts, timeZone: clockZone() }).format(d)
}

export const clockTime = (iso: string | null | undefined, locale: string): string => formatTime(iso, locale)

/** "Today", "Yesterday" or the date, for day separators (day = YYYY-MM-DD, from `calendarDay`). */
export function dayLabel(day: string, locale: string, labels: { today: string; yesterday: string }, now = new Date()): string {
  const at = /^\d{4}-\d{2}-\d{2}$/.test(day) ? Date.parse(`${day}T00:00:00Z`) : Number.NaN
  if (Number.isNaN(at)) return ''
  const diff = Math.round((Date.parse(`${calendarDay(now)}T00:00:00Z`) - at) / 86_400_000)
  if (diff === 0) return labels.today
  if (diff === 1) return labels.yesterday
  return new Intl.DateTimeFormat(loc(locale), { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(at)
}
