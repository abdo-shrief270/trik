/**
 * The one place numbers, money, dates and durations are formatted (seller app and Trik HQ share it through the ui
 * layer; functions are auto-imported).
 *
 * Brand rule: Western digits (0-9) in both languages. Every Intl formatter must use `intlLocale()`: a plain Arabic
 * locale prints Arabic-Indic digits. ESLint (`no-restricted-syntax`) and `tests/unit/digits.spec.ts` reject the
 * plain literal everywhere else.
 *
 * All functions are pure and take the UI language (`'ar' | 'en'`, from `useI18n().locale.value`).
 */

/** The Intl locale for a UI language: Arabic with Latin digits, British English otherwise. */
export function intlLocale(locale: string): string {
  return locale === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB'
}

type DateInput = string | number | Date | null | undefined

function toDate(value: DateInput): Date | null {
  if (value === null || value === undefined || value === '') return null
  const d = value instanceof Date ? value : new Date(value)
  return Number.isNaN(d.getTime()) ? null : d
}

/** 1234567.5 → "1,234,567.5"; null → "0" (a count that is not there yet reads as none). */
export function formatNumber(n: number | null | undefined, locale: string, options: Intl.NumberFormatOptions = {}): string {
  return new Intl.NumberFormat(intlLocale(locale), options).format(n ?? 0)
}

/** A ratio as a percentage: 0.3333 → "33.3%"; null → "—" (nothing to measure yet). */
export function formatPercent(ratio: number | null | undefined, locale: string, maximumFractionDigits = 1): string {
  if (ratio === null || ratio === undefined) return '—'
  // ICU wraps the Arabic percent sign in left-to-right marks: drop them, the caller sets the direction
  return new Intl.NumberFormat(intlLocale(locale), { style: 'percent', maximumFractionDigits }).format(ratio).replace(/[\u200e\u200f\u061c]/g, '')
}

/** How Arabic screens write a currency (as drawn). Any other one keeps its code: "USD 41.00". */
const ARABIC_CURRENCY: Record<string, string> = { EGP: 'ج.م', SAR: 'ر.س', AED: 'د.إ' }

/** Currencies with three digits after the point (ISO 4217, as the API's `Modules\Addresses\Domain\Currency`): 1250 is 1.250 KWD. */
const THREE_DIGITS: ReadonlySet<string> = new Set(['KWD', 'BHD', 'OMR', 'JOD', 'TND', 'LYD', 'IQD'])

/** How many digits a currency has after the point: 3 for KWD, BHD, OMR and JOD, else 2. */
export const currencyDigits = (currency?: string | null): number => (THREE_DIGITS.has(currency ?? '') ? 3 : 2)

/** How many minor units make one of a currency: 100 piastres, 1,000 Kuwaiti fils. */
export const minorPerUnit = (currency?: string | null): number => 10 ** currencyDigits(currency)

/** Minor units as a plain number of pounds, dinars…, for a chart's scale or a sort: never for arithmetic that goes back to the API. */
export const minorToMajor = (amount: number, currency?: string | null): number => amount / minorPerUnit(currency)

/** A currency next to a field or in a column title: "ج.م" in Arabic, "EGP" in English. */
export function currencyLabel(currency: string, locale: string): string {
  return (locale === 'ar' && ARABIC_CURRENCY[currency]) || currency
}

/**
 * Minor units (piastres) as money: "EGP 1,250" in English, "1,250 ج.م" in Arabic. Whole amounts drop the decimals, and
 * any other has as many as its currency: "EGP 1,250.50", "KWD 1.250";
 * null → "—". The Arabic form carries its own direction (invisible isolates), so the currency and a minus sign stay on
 * the right side of the number inside `dir="ltr"` and next to Latin text too.
 */
export function formatMoney(money: { amount: number; currency: string } | null | undefined, locale: string): string {
  if (!money) return '—'
  const digits = currencyDigits(money.currency)
  const maximumFractionDigits = money.amount % minorPerUnit(money.currency) === 0 ? 0 : digits
  const value = minorToMajor(money.amount, money.currency) + 0 // a cost of nothing, shown as a minus, is 0 and never -0
  const label = currencyLabel(money.currency, locale)
  if (label !== money.currency) {
    const n = new Intl.NumberFormat('en-GB', { minimumFractionDigits: maximumFractionDigits, maximumFractionDigits }).format(value)
    return `\u2067${money.amount < 0 ? `\u2066${n}\u2069` : n} ${label}\u2069`
  }
  // the code first in both languages, as the pages a shop's customer opens draw it
  if (digits === 3) return `\u2066${label} ${new Intl.NumberFormat('en-GB', { minimumFractionDigits: maximumFractionDigits, maximumFractionDigits }).format(value)}\u2069`
  return new Intl.NumberFormat(intlLocale(locale), {
    style: 'currency',
    currency: money.currency,
    currencyDisplay: 'code',
    maximumFractionDigits,
  }).format(value)
}

/** The clock of the screens: the shop's, set by the seller app (`useShopClock`). Nobody set one (Trik HQ, a shopper's page): the device's. */
let clock: () => string | undefined = () => undefined

/** Sets the clock that dates and times are shown on when no zone is given; what it returns takes it off again (not one set since). */
export function setClock(zone: () => string | undefined): () => void {
  clock = zone
  return () => { if (clock === zone) clock = () => undefined }
}

/** The zone dates and times are shown in when none is given. */
export const clockZone = (): string => clock() ?? Intl.DateTimeFormat().resolvedOptions().timeZone

/** The calendar day of a moment ("2026-12-14") on that clock; empty or invalid → "". */
export function calendarDay(value: DateInput, timeZone: string = clockZone()): string {
  const d = toDate(value)
  return d ? todayIn(timeZone, d) : ''
}

// The month in words: `dateStyle: 'medium'` writes Arabic dates in digits only ("23/12/2026").
const MEDIUM = { day: 'numeric', month: 'short', year: 'numeric' } as const satisfies Intl.DateTimeFormatOptions

/** "14 Dec 2026" (`medium`; in Arabic "14 ديسمبر 2026"), "14 December 2026" (`long`) or "14 Dec" (`short`); empty or invalid → "". */
export function formatDate(value: DateInput, locale: string, style: 'short' | 'medium' | 'long' = 'medium', timeZone?: string): string {
  const d = toDate(value)
  if (!d) return ''
  const options: Intl.DateTimeFormatOptions = style === 'short' ? { day: 'numeric', month: 'short' } : style === 'medium' ? MEDIUM : { dateStyle: style }
  // "2026-12-14" alone is a day, not a moment: it is the same day in every zone (read as midnight UTC, New York showed the 13th)
  const zone = typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value) ? 'UTC' : timeZone ?? clock()
  return new Intl.DateTimeFormat(intlLocale(locale), { ...options, timeZone: zone }).format(d)
}

/** "14 Dec 2026, 15:04"; empty or invalid → "". Without `timeZone`: the shop's clock (`setClock`). */
export function formatDateTime(value: DateInput, locale: string, timeZone?: string): string {
  const d = toDate(value)
  return d ? new Intl.DateTimeFormat(intlLocale(locale), { ...MEDIUM, hour: '2-digit', minute: '2-digit', timeZone: timeZone ?? clock() }).format(d) : ''
}

/** "15:04" (or "3:04 م"); empty or invalid → "". */
export function formatTime(value: DateInput, locale: string, timeZone?: string): string {
  const d = toDate(value)
  return d ? new Intl.DateTimeFormat(intlLocale(locale), { hour: '2-digit', minute: '2-digit', timeZone: timeZone ?? clock() }).format(d) : ''
}

/** Minutes as "1 h 30 min" / "13 min"; null → "—". The unit words come from the caller's i18n. */
export function formatDuration(minutes: number | null | undefined, locale: string, units: { h: string; min: string }): string {
  if (minutes === null || minutes === undefined) return '—'
  const total = Math.round(minutes)
  const h = formatNumber(Math.floor(total / 60), locale, { maximumFractionDigits: 0 })
  const m = formatNumber(total % 60, locale, { maximumFractionDigits: 0 })
  if (total < 60) return `${m} ${units.min}`
  return total % 60 === 0 ? `${h} ${units.h}` : `${h} ${units.h} ${m} ${units.min}`
}

/** "12 minutes ago", "3 days ago", "in 2 hours", in the UI language. Don't put it in a live region: it ticks. */
export function relativeTime(iso: string, locale: string, now: number = Date.now()): string {
  const seconds = Math.round((new Date(iso).getTime() - now) / 1000)
  const units: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]]
  const rtf = new Intl.RelativeTimeFormat(intlLocale(locale), { numeric: 'auto' })
  for (const [unit, size] of units) {
    if (Math.abs(seconds) >= size) return rtf.format(Math.round(seconds / size), unit)
  }
  return rtf.format(0, 'minute')
}

/** A phone the API masked (`+2010••••5678`, #85): nothing to search, call or copy. */
export const isMaskedPhone = (phone: string | null | undefined): boolean => !!phone && /[•*]/.test(phone)

/** "201012345678" → "+20 101 234 5678" (Egyptian mobiles grouped; others just get the +). Show it with dir="ltr". */
export function formatPhone(digits: string | null | undefined): string {
  if (!digits) return '—'
  // masked for people without `contacts.pii.view` (#85): shown as the API sent it, never rebuilt from its digits
  if (isMaskedPhone(digits)) return digits.startsWith('+') ? digits : `+${digits}`
  const d = digits.replace(/\D/g, '')
  const eg = d.match(/^20(1\d)(\d{4})(\d{4})$/)
  return eg ? `+20 ${eg[1]} ${eg[2]} ${eg[3]}` : `+${d}`
}

/**
 * An order number without its leading "#": stores send "#1001" (Shopify's `name`, EasyOrders' short id) while
 * manual orders have none, and every screen and message adds its own "#".
 */
export function orderNo(n: string | number | null | undefined): string {
  return n == null ? '' : String(n).replace(/^#+/, '').trim()
}

const EASTERN_DIGITS = /[\u0660-\u0669\u06f0-\u06f9]/g

/** Is there an Arabic-Indic (٠-٩) or Persian (۰-۹) digit in the text? Copy and formatted output must have none. */
export function hasEasternDigits(text: string): boolean {
  return text.search(EASTERN_DIGITS) !== -1
}

/** What a seller typed on an Arabic keyboard ("١٢٥٠") as Western digits ("1250"), before parsing or sending it. */
export function toWesternDigits(text: string): string {
  return text.replace(EASTERN_DIGITS, (d) => String(d.charCodeAt(0) - (d.charCodeAt(0) >= 0x06f0 ? 0x06f0 : 0x0660)))
}

export type PluralForm = 'one' | 'two' | 'few' | 'many' | 'other'

/**
 * Which form of a counted word a number takes: English has two ("1 hour", "3 hours"); Arabic has more ("ساعة واحدة",
 * "ساعتين", "3 ساعات", "12 ساعة"). Messages keep one key per form:
 *
 *   t(`rules.hours.${pluralForm(n, locale)}`, { n })
 */
export function pluralForm(n: number, locale: string): PluralForm {
  const form = new Intl.PluralRules(locale === 'ar' ? 'ar' : 'en').select(n)
  return form === 'zero' ? 'other' : form
}

/** How far a time zone is from UTC at an instant, in minutes east ("Africa/Cairo" in winter: 120). Unknown zone: 0. */
export function zoneOffsetMinutes(at: Date, timeZone: string): number {
  try {
    const parts = new Intl.DateTimeFormat('en-US', { timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' }).formatToParts(at)
    const n = (type: string) => Number(parts.find((p) => p.type === type)?.value ?? 0)
    const wall = Date.UTC(n('year'), n('month') - 1, n('day'), n('hour'), n('minute'), n('second'))
    return Math.round((wall - Math.floor(at.getTime() / 1000) * 1000) / 60_000)
  } catch {
    return 0
  }
}

/**
 * A calendar day in a time zone as two instants, for a date filter sent to the API: the first and the last
 * millisecond of that day **where the workspace is**, not where the browser is.
 *
 *   dayBounds('2026-12-14', 'Africa/Cairo')  →  { from: '2026-12-13T22:00:00.000Z', to: '2026-12-14T21:59:59.999Z' }
 *
 * Null for anything that is not a real YYYY-MM-DD date.
 */
export function dayBounds(day: string, timeZone: string): { from: string; to: string } | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day)
  if (!m) return null
  const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])]
  const probe = new Date(Date.UTC(y, mo - 1, d))
  if (probe.getUTCFullYear() !== y || probe.getUTCMonth() !== mo - 1 || probe.getUTCDate() !== d) return null
  // Midnight on the wall clock: take the zone's offset at a first guess, then once more where a clock change sits between.
  const startOf = (wall: number) => {
    const first = wall - zoneOffsetMinutes(new Date(wall), timeZone) * 60_000
    return wall - zoneOffsetMinutes(new Date(first), timeZone) * 60_000
  }
  const from = startOf(Date.UTC(y, mo - 1, d))
  const next = startOf(Date.UTC(y, mo - 1, d + 1))
  return { from: new Date(from).toISOString(), to: new Date(next - 1).toISOString() }
}

/** Today's date ("YYYY-MM-DD") on the wall clock of a time zone: the latest day a date filter can ask for. */
export function todayIn(timeZone: string, now: Date = new Date()): string {
  return new Date(now.getTime() + zoneOffsetMinutes(now, timeZone) * 60_000).toISOString().slice(0, 10)
}

/** "UTC+2", "UTC−5", "UTC+5:30": a time zone's distance from UTC at an instant (Western digits, a real minus sign). */
export function zoneOffsetLabel(timeZone: string, at: Date = new Date()): string {
  const minutes = zoneOffsetMinutes(at, timeZone)
  const abs = Math.abs(minutes)
  const rest = abs % 60
  return `UTC${minutes < 0 ? '−' : '+'}${Math.floor(abs / 60)}${rest ? `:${String(rest).padStart(2, '0')}` : ''}`
}
