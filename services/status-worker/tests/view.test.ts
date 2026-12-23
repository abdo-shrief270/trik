import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { deviceTheme } from '../src/build/deviceTheme'
import { ago, cairoTime, duration, isolate, percent, tally } from '../src/shared/i18n'
import type { Incident } from '../src/shared/status'
import { aboutRows, byMonth, counts, edge, isStale, spanLabel, statusLabel, windowLine } from '../src/shared/view'

const NOW = Date.parse('2026-12-23T08:42:00Z')
const make = (over: Partial<Incident>): Incident => ({
  id: '0193f000-0000-7000-8000-0000000000a1', kind: 'incident', status: 'investigating', impact: 'minor', components: ['api'], title: { ar: 'عطل', en: 'Incident' },
  started_at: '2026-12-23T08:05:00Z', resolved_at: null, scheduled_start: null, scheduled_end: null, updates: [], ...over,
})
const planned = make({ kind: 'maintenance', status: 'scheduled', impact: 'none', started_at: '2026-12-24T21:00:00Z', scheduled_start: '2026-12-24T21:00:00Z', scheduled_end: '2026-12-24T21:25:00Z' })
const done = make({ status: 'resolved', impact: 'major', started_at: '2026-12-09T12:10:00Z', resolved_at: '2026-12-09T13:02:00Z' })

describe('what the page says about an incident', () => {
  it('counts how long it lasted, has lasted, or is planned to last', () => {
    expect(spanLabel(make({}), 'en', NOW)).toBe('37 min so far')
    expect(spanLabel(done, 'en', NOW)).toBe('52 min')
    expect(spanLabel(planned, 'en', NOW)).toBe('Planned: 25 min')
  })
  it('says nothing when the dates make no sense', () => {
    expect(spanLabel(make({ started_at: 'soon' }), 'en', NOW)).toBe('')
    expect(spanLabel(make({ resolved_at: '2026-12-01T00:00:00Z' }), 'en', NOW)).toBe('')
    expect(windowLine(make({ started_at: 'soon', resolved_at: 'later' }), 'en', NOW)).toBe('')
  })
  it('writes the window once per day, in Cairo time', () => {
    expect(windowLine(done, 'en', NOW)).toBe('9 December, 14:10 – 15:02 Cairo time · lasted 52 minutes')
    expect(windowLine(planned, 'en', NOW)).toBe('24 December, 23:00 – 23:25 Cairo time')
  })
  it('shows no chip for a status it has no words for', () => {
    expect(statusLabel('a-status-added-later', 'en')).toBe('')
    expect(aboutRows(make({ status: 'x', components: [] }), 'en', NOW).map((r) => r.key)).toEqual(['started', 'span', 'impact'])
  })
  it('colours the edge by what it is, and green once it is over', () => {
    expect([make({}), make({ impact: 'critical' }), done, planned].map(edge)).toEqual(['degraded', 'outage', 'operational', 'maintenance'])
  })
  it('calls the checks late after five minutes, even in a tab that cannot refresh', () => {
    const s = { stale: false, checked_at: '2026-12-23T08:40:00Z' }
    expect(isStale(s, NOW)).toBe(false)
    expect(isStale(s, NOW + 6 * 60_000)).toBe(true)
  })
})

describe('the history', () => {
  const all = [done, planned, make({}), make({ started_at: '2026-11-30T22:30:00Z' }), make({ started_at: 'bad' })]
  it('groups by the Cairo month, newest first, with a tally', () => {
    // 22:30 UTC on 30 November is already December in Cairo
    expect(byMonth(all, 'en').map((m) => [m.title, m.list.length, m.tally])).toEqual([['December 2026', 4, '3 incidents, 1 maintenance']])
    expect(byMonth(all, 'en', 'maintenance').map((m) => m.list.length)).toEqual([1])
    expect(counts(all)).toEqual({ all: 5, incident: 4, maintenance: 1 })
  })
})

describe('words and numbers', () => {
  it('uses Western digits and Egyptian counting in Arabic', () => {
    expect(ago('2026-12-23T08:34:00Z', 'ar', NOW)).toBe('من 8 دقايق')
    expect(ago('2026-12-23T08:40:00Z', 'ar', NOW)).toBe('من دقيقتين')
    expect(duration(72 * 60_000, 'ar')).toBe('ساعة و12 دقيقة')
    expect(tally(2, 1, 'ar')).toBe('عطلين وصيانة')
    expect(cairoTime('2026-12-20T21:25:00Z', 'ar')).toMatch(/^20 ديسمبر، 23:25$/)
  })
  it('never rounds uptime up to 100', () => {
    expect(percent(0.99999)).toBe('99.99')
    expect(percent(null)).toBe('–')
  })
  it('isolates Latin names in Arabic, once', () => {
    const once = isolate('مزامنة Shopify وEasyOrders')
    expect(once).toBe('مزامنة \u2066Shopify\u2069 و\u2066EasyOrders\u2069')
    expect(isolate(once)).toBe(once)
  })
})

describe('the device theme', () => {
  const css = readFileSync(new URL('../../../packages/design-tokens/tokens.css', import.meta.url), 'utf8')
  it('turns the shared dark tokens into a media query, and fails the build if they move', () => {
    const out = deviceTheme(css)
    expect(out).toContain('@media screen and (prefers-color-scheme: dark) {\n:root {')
    expect(out).not.toContain('[data-theme="dark"] {')
    expect(() => deviceTheme(':root {}')).toThrow(/dark theme block/)
  })
})
