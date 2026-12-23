import { describe, expect, it } from 'vitest'
import { sentenceStart, whenOf } from '../../layers/ui/utils/when'

// 23 December 2026 is a Wednesday; Cairo is two hours ahead of UTC.
const now = new Date('2026-12-23T12:00:00Z')
const at = (iso: string, locale = 'en', zone = 'Africa/Cairo') => whenOf(iso, locale, zone, now)

describe('when something is, the way people say it', () => {
  it('is today, tomorrow or yesterday on the shop\'s clock, with the time', () => {
    expect(at('2026-12-23T19:04:00Z')).toEqual({ day: 'today', time: '21:04', date: '' })
    expect(at('2026-12-24T11:04:00Z')).toEqual({ day: 'tomorrow', time: '13:04', date: '' })
    expect(at('2026-12-22T08:00:00Z')).toMatchObject({ day: 'yesterday', time: '10:00' })
    // 23:30 UTC is already tomorrow in Cairo, and still today in New York
    expect(at('2026-12-23T23:30:00Z')).toMatchObject({ day: 'tomorrow', time: '01:30' })
    expect(at('2026-12-23T23:30:00Z', 'en', 'America/New_York')).toMatchObject({ day: 'today', time: '18:30' })
  })
  it('is a weekday inside a week, either way, and the date beyond it', () => {
    expect(at('2026-12-26T10:00:00Z')).toMatchObject({ day: 'weekday', date: 'Sat' })
    expect(at('2026-12-18T10:00:00Z')).toMatchObject({ day: 'weekday', date: 'Fri' })
    expect(at('2026-12-30T10:00:00Z')).toMatchObject({ day: 'date', date: '30 Dec' })
    expect(at('2027-01-04T10:00:00Z')).toMatchObject({ day: 'date', date: '4 Jan 2027' })
  })
  it('starts a cell with a capital, in English', () => {
    expect(sentenceStart('today 21:04')).toBe('Today 21:04')
    expect(sentenceStart('\u2068yesterday 9:00')).toBe('\u2068Yesterday 9:00')
    expect([sentenceStart('23 Dec'), sentenceStart('النهارده 21:04'), sentenceStart('')]).toEqual(['23 Dec', 'النهارده 21:04', ''])
  })
  it('prints Western digits in Arabic, and nothing for nothing', () => {
    expect(JSON.stringify(at('2026-12-10T19:04:00Z', 'ar'))).not.toMatch(/[٠-٩]/)
    expect(at('')).toBeNull()
    expect(at('soon')).toBeNull()
  })
})
