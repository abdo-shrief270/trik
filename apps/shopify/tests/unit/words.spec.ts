import { beforeEach, describe, expect, it } from 'vitest'
import { age, ago, allWords, clock, day, duration, language, languageOf, number, orders, t } from '../../src/i18n'

beforeEach(() => void (language.value = 'en'))

describe('the page\'s words', () => {
  it('are all in both languages, with the same values, and Western digits', () => {
    for (const [key, { ar, en }] of Object.entries(allWords)) {
      expect(ar.trim(), key).not.toBe('')
      expect(en.trim(), key).not.toBe('')
      expect(ar, key).not.toMatch(/[٠-٩]/)
      expect((ar.match(/\{\w+\}/g) ?? []).sort(), key).toEqual((en.match(/\{\w+\}/g) ?? []).sort())
    }
  })

  it('follow the admin\'s language', () => {
    expect(['ar', 'ar-EG', 'AR-sa', 'en-US', 'fr', undefined].map(languageOf)).toEqual(['ar', 'ar', 'ar', 'en', 'en', 'en'])
    language.value = 'ar'
    expect(t('done', { n: number(1) })).toBe('خلص 1 من 4')
    expect(number(1420)).toBe('1,420')
  })

  it('say dates and times as the drawings do', () => {
    const now = Date.parse('2026-12-24T12:00:00Z')
    expect(t('today', { day: day('2026-12-24') })).toBe('Today, Thursday 24 December')
    expect([120, 240, 60, 30, 1440, 90].map(duration)).toEqual(['2 hours', '4 hours', '1 hour', '30 minutes', '1 day', '1 hour 30 minutes'])
    expect(ago('2026-12-24T11:56:00Z', now)).toBe('4 minutes ago')
    expect(age('2026-12-24T09:50:00Z', now)).toBe('2 h')
    expect(clock('2026-12-24T08:42:00Z', 'Africa/Cairo', '2026-12-24')).toEqual({ text: '10:42', today: true })
    expect(clock('2026-12-23T08:42:00Z', 'Africa/Cairo', '2026-12-24')).toEqual({ text: '23 December, 10:42', today: false })

    language.value = 'ar'
    expect(t('today', { day: day('2026-12-24') })).toBe('النهارده، الخميس 24 ديسمبر')
    expect([120, 240, 60, 30, 1440, 660].map(duration)).toEqual(['ساعتين', '4 ساعات', 'ساعة', '30 دقيقة', 'يوم', '11 ساعة'])
    expect(ago('2026-12-24T11:56:00Z', now)).toBe('من 4 دقايق')
    expect([1, 2, 6, 11].map(orders)).toEqual(['طلب', 'طلبين', '6 طلبات', '11 طلب'])
  })
})
