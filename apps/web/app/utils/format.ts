/**
 * Chat-style times for the seller app (viewer's own time zone). Everything else (numbers, money, dates, phones,
 * order numbers) is in the shared kit: layers/ui/utils/format.ts.
 */
import { intlLocale as loc } from '../../layers/ui/utils/format'

/** 10:44 today, "Tue" this week, "28 Nov" before that. */
export function shortTime(iso: string | null | undefined, locale: string, now = new Date()): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const sameDay = d.toDateString() === now.toDateString()
  const days = (now.getTime() - d.getTime()) / 86_400_000
  const opts: Intl.DateTimeFormatOptions = sameDay ? { hour: '2-digit', minute: '2-digit' } : days < 6 ? { weekday: 'short' } : { day: 'numeric', month: 'short' }
  return new Intl.DateTimeFormat(loc(locale), opts).format(d)
}

export function clockTime(iso: string | null | undefined, locale: string): string {
  if (!iso) return ''
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '' : new Intl.DateTimeFormat(loc(locale), { hour: '2-digit', minute: '2-digit' }).format(d)
}

/** "Today", "Yesterday" or the date, for day separators (day = YYYY-MM-DD, local). */
export function dayLabel(day: string, locale: string, labels: { today: string; yesterday: string }, now = new Date()): string {
  const [y, m, d] = day.split('-').map(Number)
  if (!y || !m || !d) return ''
  const date = new Date(y, m - 1, d)
  const diff = Math.round((new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime() - date.getTime()) / 86_400_000)
  if (diff === 0) return labels.today
  if (diff === 1) return labels.yesterday
  return new Intl.DateTimeFormat(loc(locale), { weekday: 'long', day: 'numeric', month: 'long' }).format(date)
}
