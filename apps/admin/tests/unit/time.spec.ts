import { describe, expect, it } from 'vitest'
import { addDays, cairoDay, fromCairoInput, toCairoInput, whenText } from '../../app/utils/time'

const words = { today: 'Today', yesterday: 'Yesterday' }
const now = new Date('2026-12-23T10:00:00Z') // 12:00 in Cairo

describe("HQ's clock (Cairo)", () => {
  it('reads and writes a date field in Cairo time, winter and summer', () => {
    expect(fromCairoInput('2026-12-29T10:00')).toBe('2026-12-29T08:00:00.000Z')
    expect(fromCairoInput('2026-07-01T10:00')).toBe('2026-07-01T07:00:00.000Z')
    for (const iso of ['2026-12-29T08:00:00.000Z', '2026-07-01T07:00:00.000Z', '2026-10-29T19:30:00.000Z']) expect(fromCairoInput(toCairoInput(iso))).toBe(iso)
  })

  it('refuses what is not a date', () => {
    for (const v of ['', 'soon', '2026-13-01T10:00', '2026-12-29']) expect(fromCairoInput(v)).toBeNull()
    expect(toCairoInput(null)).toBe('')
    expect(toCairoInput('nope')).toBe('')
  })

  it('takes the day from Cairo, not from UTC', () => {
    expect(cairoDay('2026-12-22T22:30:00Z')).toBe('2026-12-23')
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(addDays('2026-03-01', -1)).toBe('2026-02-28')
  })

  it('says today and yesterday, then the day, then the year once it differs', () => {
    expect(whenText('2026-12-22T22:30:00Z', 'en', words, now)).toBe('Today, 00:30')
    expect(whenText('2026-12-22T10:00:00Z', 'en', words, now)).toBe('Yesterday, 12:00')
    expect(whenText('2026-12-01T10:00:00Z', 'en', words, now)).toMatch(/1 Dec.*12:00/)
    expect(whenText('2025-12-01T10:00:00Z', 'en', words, now)).toContain('2025')
    expect(whenText(null, 'en', words, now)).toBe('–')
    expect(whenText('2026-12-23T09:00:00Z', 'ar', { today: 'النهارده', yesterday: 'امبارح' }, now)).toMatch(/^النهارده، 11:00/)
  })
})
