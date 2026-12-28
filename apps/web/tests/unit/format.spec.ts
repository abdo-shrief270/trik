import { afterEach, describe, expect, it } from 'vitest'
import {
  calendarDay, clockZone, currencyLabel, formatDate, formatDateTime, formatDuration, formatMoney, formatNumber, formatPercent, formatPhone, formatTime,
  hasEasternDigits, intlLocale, orderNo, pluralForm, relativeTime, setClock, toWesternDigits,
} from '../../layers/ui/utils/format'
import { clockTime, dayLabel, shortTime } from '../../app/utils/format'
import { groupByDay } from '../../layers/inbox/utils/inbox'
import { sinceDay } from '../../layers/onboarding/utils/featurePages'

describe('orderNo', () => {
  it('drops the "#" stores send, so screens show "#1001" once', () => {
    expect(orderNo('#1001')).toBe('1001') // Shopify's name
    expect(orderNo('#A1B2C3D4')).toBe('A1B2C3D4') // EasyOrders' short id
    expect(orderNo('##7')).toBe('7')
  })

  it('keeps numbers without a "#" and handles empty values', () => {
    expect(orderNo('1001')).toBe('1001')
    expect(orderNo(1001)).toBe('1001')
    expect(orderNo(null)).toBe('')
    expect(orderNo(undefined)).toBe('')
  })
})

describe('the shared formatters', () => {
  const iso = '2026-12-14T15:04:00Z'

  it('uses Latin digits for Arabic and British English otherwise', () => {
    expect(intlLocale('ar')).toBe('ar-EG-u-nu-latn')
    expect(intlLocale('en')).toBe('en-GB')
  })

  it('formats numbers, percentages and money', () => {
    expect(formatNumber(1234567.5, 'en')).toBe('1,234,567.5')
    expect(formatNumber(1234567.5, 'ar')).toBe('1,234,567.5')
    expect(formatNumber(null, 'en')).toBe('0')
    expect(formatPercent(0.3333, 'en')).toBe('33.3%')
    expect(formatPercent(0.3333, 'ar')).toBe('33.3%')
    expect(formatPercent(0.5, 'en', 0)).toBe('50%')
    expect(formatPercent(null, 'ar')).toBe('—')
    expect(formatMoney({ amount: 125000, currency: 'EGP' }, 'en')).toMatch(/^EGP\s1,250$/) // a no-break space
    expect(formatMoney({ amount: 125050, currency: 'EGP' }, 'en')).toMatch(/^EGP\s1,250\.50$/)
    // Arabic: the number, then the currency as people write it, isolated so it reads right inside any direction
    for (const l of ['ar', 'en']) expect(formatMoney({ amount: -0, currency: 'EGP' }, l)).toBe(formatMoney({ amount: 0, currency: 'EGP' }, l)) // a cost of nothing
    expect(formatMoney({ amount: 125000, currency: 'EGP' }, 'ar')).toBe('\u20671,250 ج.م\u2069')
    expect(formatMoney({ amount: 125050, currency: 'EGP' }, 'ar')).toBe('\u20671,250.50 ج.م\u2069')
    expect(formatMoney({ amount: -20500, currency: 'EGP' }, 'ar')).toBe('\u2067\u2066-205\u2069 ج.م\u2069')
    expect(formatMoney({ amount: 125000, currency: 'SAR' }, 'ar')).toContain('1,250 ر.س')
    expect(formatMoney({ amount: 4100, currency: 'USD' }, 'ar')).toMatch(/USD/)
    expect([currencyLabel('EGP', 'ar'), currencyLabel('EGP', 'en'), currencyLabel('USD', 'ar')]).toEqual(['ج.م', 'EGP', 'USD'])
    expect(formatMoney(null, 'ar')).toBe('—')
  })

  it('formats dates and times, and nothing for a missing or broken value', () => {
    expect(formatDate(iso, 'en', 'medium', 'UTC')).toBe('14 Dec 2026')
    expect(formatDate(iso, 'en', 'long', 'UTC')).toBe('14 December 2026')
    expect(formatDate(iso, 'en', 'short', 'UTC')).toBe('14 Dec')
    expect(formatDateTime(iso, 'en', 'Africa/Cairo')).toBe('14 Dec 2026, 17:04')
    expect(formatTime(iso, 'en', 'UTC')).toBe('15:04')
    expect(formatDate(iso, 'ar', 'long', 'UTC')).toBe('14 ديسمبر 2026')
    for (const empty of [null, undefined, '', 'not a date']) {
      expect(formatDate(empty, 'en')).toBe('')
      expect(formatDateTime(empty, 'ar')).toBe('')
      expect(formatTime(empty, 'ar')).toBe('')
    }
  })

  it('reads durations and relative times', () => {
    const u = { h: 'h', min: 'min' }
    expect(formatDuration(90, 'en', u)).toBe('1 h 30 min')
    expect(formatDuration(12.5, 'en', u)).toBe('13 min')
    expect(formatDuration(120, 'en', u)).toBe('2 h')
    expect(formatDuration(null, 'en', u)).toBe('—')
    expect(formatDuration(65, 'ar', { h: 'س', min: 'د' })).toBe('1 س 5 د')
    const now = Date.parse(iso)
    expect(relativeTime('2026-12-14T14:52:00Z', 'en', now)).toBe('12 minutes ago')
    expect(relativeTime('2026-12-16T15:04:00Z', 'en', now)).toBe('in 2 days')
    expect(relativeTime('2026-12-11T15:04:00Z', 'ar', now)).toMatch(/3/)
  })

  it('groups Egyptian mobiles', () => {
    expect(formatPhone('201012345678')).toBe('+20 10 1234 5678')
    expect(formatPhone('971501234567')).toBe('+971501234567')
    expect(formatPhone(null)).toBe('—')
  })

  // The brand book: Western digits in both languages. A plain 'ar-EG' formatter prints ٠-٩.
  it('never prints Arabic-Indic digits in Arabic', () => {
    const now = new Date(iso)
    const outputs = [
      formatNumber(9876543210.12, 'ar'),
      formatPercent(0.987, 'ar'),
      formatMoney({ amount: 987654, currency: 'EGP' }, 'ar'),
      formatDate(iso, 'ar'), formatDate(iso, 'ar', 'long'), formatDate(iso, 'ar', 'short'),
      formatDateTime(iso, 'ar'), formatTime(iso, 'ar'),
      formatDuration(1234, 'ar', { h: 'س', min: 'د' }),
      relativeTime('2026-12-01T00:00:00Z', 'ar', now.getTime()),
      shortTime(iso, 'ar', now), shortTime('2026-11-01T10:00:00Z', 'ar', now), clockTime(iso, 'ar'),
      dayLabel('2026-12-01', 'ar', { today: 'النهارده', yesterday: 'امبارح' }, now),
    ]
    for (const text of outputs) {
      expect(text).not.toBe('')
      expect(hasEasternDigits(text), text).toBe(false)
    }
  })

  it('turns typed Arabic-Indic and Persian digits into Western ones', () => {
    expect(toWesternDigits('١٢٥٠')).toBe('1250')
    expect(toWesternDigits('۳۰ قطعة')).toBe('30 قطعة')
    expect(toWesternDigits('abc 42')).toBe('abc 42')
    expect(hasEasternDigits('٧ أيام')).toBe(true)
    expect(hasEasternDigits('7 أيام')).toBe(false)
  })
})

describe('pluralForm', () => {
  it('gives English two forms', () => {
    expect(pluralForm(1, 'en')).toBe('one')
    expect([0, 2, 7, 24, 1.5].map((n) => pluralForm(n, 'en'))).toEqual(['other', 'other', 'other', 'other', 'other'])
  })

  it('gives Arabic its counted forms: ساعة واحدة، ساعتين، 4 ساعات، 12 ساعة', () => {
    expect(pluralForm(1, 'ar')).toBe('one')
    expect(pluralForm(2, 'ar')).toBe('two')
    expect([3, 7, 10].map((n) => pluralForm(n, 'ar'))).toEqual(['few', 'few', 'few'])
    expect([11, 30, 90].map((n) => pluralForm(n, 'ar'))).toEqual(['many', 'many', 'many'])
    expect(pluralForm(0, 'ar')).toBe('other')
    expect(pluralForm(100, 'ar')).toBe('other')
  })
})

describe("the shop's clock", () => {
  let off = () => {}
  afterEach(() => off())
  const late = '2026-12-14T22:30:00Z' // the 15th in Cairo and Tokyo, still the 14th in New York

  it('is what every time is shown on, wherever the person is', () => {
    for (const [zone, day, time, label] of [['Africa/Cairo', '2026-12-15', '00:30', 'Today'], ['Asia/Tokyo', '2026-12-15', '07:30', 'Today'], ['America/New_York', '2026-12-14', '17:30', 'Yesterday']] as const) {
      off = setClock(() => zone)
      expect([clockZone(), calendarDay(late), clockTime(late, 'en'), formatTime(late, 'en')], zone).toEqual([zone, day, time, time])
      const now = new Date('2026-12-15T21:00:00Z') // the 15th in Cairo (23:00) and New York; the 16th in Tokyo
      expect(dayLabel(calendarDay(late), 'en', { today: 'Today', yesterday: 'Yesterday' }, now), zone).toBe(zone === 'Asia/Tokyo' ? 'Yesterday' : label)
      expect(sinceDay(late, now), zone).toBe(zone === 'Africa/Cairo' ? 'today' : 'yesterday')
    }
  })

  it("separates a chat's messages where the shop's day ends", () => {
    off = setClock(() => 'Africa/Cairo')
    const at = (id: string, created_at: string) => ({ id, created_at })
    expect(groupByDay([at('b', late), at('a', '2026-12-14T21:30:00Z')]).map((g) => g.day)).toEqual(['2026-12-14', '2026-12-15'])
    expect(shortTime('2026-12-14T21:30:00Z', 'en', new Date(late))).toBe('Mon') // 23:30 yesterday there
  })

  it('a zone that is given wins, and a clock that was taken off is gone', () => {
    const device = clockZone()
    const first = setClock(() => 'Asia/Tokyo')
    expect(formatTime(late, 'en', 'Africa/Cairo')).toBe('00:30')
    off = setClock(() => 'Africa/Cairo')
    first() // the page before this one left: not its clock any more
    expect(clockZone()).toBe('Africa/Cairo')
    off()
    expect(clockZone()).toBe(device)
  })
})
