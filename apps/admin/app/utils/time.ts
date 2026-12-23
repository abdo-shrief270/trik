/**
 * HQ's clock is Cairo's, whatever the staff member's computer says: the audit log, the release calendar and every
 * date field agree with each other. Pure (tested in tests/unit/time.spec.ts); components use `useWhen()`.
 */
import { formatDate, formatDateTime, formatTime, todayIn, zoneOffsetMinutes } from '../../../web/layers/ui/utils/format'

export const HQ_ZONE = 'Africa/Cairo'

/** The Cairo day of an instant, `YYYY-MM-DD`. */
export function cairoDay(iso: string | Date): string {
  return todayIn(HQ_ZONE, new Date(iso))
}

/** `YYYY-MM-DD` moved by whole days (calendar arithmetic, no time zone in it). */
export function addDays(day: string, n: number): string {
  const d = new Date(`${day}T12:00:00Z`)
  d.setUTCDate(d.getUTCDate() + n)
  return d.toISOString().slice(0, 10)
}

/** An instant as a `datetime-local` value in Cairo time (`2026-12-29T10:00`), or '' for none. */
export function toCairoInput(iso: string | null | undefined): string {
  if (!iso) return ''
  const at = new Date(iso)
  if (Number.isNaN(at.getTime())) return ''
  return new Date(at.getTime() + zoneOffsetMinutes(at, HQ_ZONE) * 60_000).toISOString().slice(0, 16)
}

/** A `datetime-local` value read as Cairo time → the instant (ISO, UTC), or null when it is not a date. */
export function fromCairoInput(value: string): string | null {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value)) return null
  const wall = new Date(`${value}:00Z`)
  if (Number.isNaN(wall.getTime())) return null
  // the offset depends on the instant, and the instant on the offset: two passes settle it around a clock change
  let at = new Date(wall.getTime() - zoneOffsetMinutes(wall, HQ_ZONE) * 60_000)
  at = new Date(wall.getTime() - zoneOffsetMinutes(at, HQ_ZONE) * 60_000)
  return at.toISOString()
}

export interface WhenWords { today: string; yesterday: string }

/** "Today, 10:41", "Yesterday, 18:02", "21 Dec, 14:20", and the year once it is another one. */
export function whenText(iso: string | null | undefined, locale: string, words: WhenWords, now: Date = new Date()): string {
  if (!iso || Number.isNaN(new Date(iso).getTime())) return '–'
  const day = cairoDay(iso)
  const today = cairoDay(now)
  const time = formatTime(iso, locale, HQ_ZONE)
  const sep = locale === 'ar' ? '، ' : ', '
  if (day === today) return `${words.today}${sep}${time}`
  if (day === addDays(today, -1)) return `${words.yesterday}${sep}${time}`
  if (day.slice(0, 4) === today.slice(0, 4)) return `${formatDate(iso, locale, 'short', HQ_ZONE)}${sep}${time}`
  return formatDateTime(iso, locale, HQ_ZONE)
}
