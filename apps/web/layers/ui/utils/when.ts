import { formatDate, formatTime, intlLocale, todayIn } from './format'

/** Short times for lists, deadlines and timelines. Pure; tested in tests/unit/when.spec.ts. */
export type WhenDay = 'today' | 'tomorrow' | 'yesterday' | 'weekday' | 'date'
export interface When { day: WhenDay; time: string; date: string }

/**
 * An instant the way people say it, on the shop's clock (never the browser's): today, tomorrow or yesterday with the
 * time; the weekday with the time inside a week, either way; the date beyond that (the year only when it is another).
 * Null when it is empty or not a date.
 */
export function whenOf(iso: string | null | undefined, locale: string, timeZone: string, now: Date = new Date()): When | null {
  const at = iso ? new Date(iso) : null
  if (!at || Number.isNaN(at.getTime())) return null
  const [day, today] = [todayIn(timeZone, at), todayIn(timeZone, now)]
  const days = Math.round((Date.parse(day) - Date.parse(today)) / 86_400_000)
  const time = formatTime(at, locale, timeZone)
  if (days === 0 || days === 1 || days === -1) return { day: days === 0 ? 'today' : days === 1 ? 'tomorrow' : 'yesterday', time, date: '' }
  if (Math.abs(days) < 7) return { day: 'weekday', time, date: weekday(at, locale, timeZone) }
  return { day: 'date', time, date: formatDate(at, locale, day.slice(0, 4) === today.slice(0, 4) ? 'short' : 'medium', timeZone) }
}
const weekday = (at: Date, locale: string, timeZone: string) => new Intl.DateTimeFormat(intlLocale(locale), { weekday: 'short', timeZone }).format(at)

/** The first letter as a sentence starts: "today 10:34" → "Today 10:34". Arabic has no capitals, and nothing else changes. */
export const sentenceStart = (text: string): string => {
  const first = text.match(/[\p{L}\p{N}]/u)
  return first ? text.slice(0, first.index) + first[0].toLocaleUpperCase('en') + text.slice(first.index! + first[0].length) : text
}
