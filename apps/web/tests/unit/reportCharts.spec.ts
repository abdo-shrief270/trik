import { describe, expect, it } from 'vitest'
import {
  adTotals, amountDelta, axisDays, courierPlaces, courierTotals, extreme, heatStep, missingRates, niceScale, pointsDelta, relativeDelta, safeHttps, savedRefusals, type CourierRow,
} from '../../layers/analytics/utils/charts'
import { courierName } from '../../layers/analytics/utils/couriers'
import { REPORTS, reportTabs, teamPages } from '../../layers/analytics/utils/tabs'
import { featureForPath } from '../../app/utils/shell'
import type { FeatureView } from '../../app/utils/features'

describe('the chart axis', () => {
  it('starts at zero and ends on a round number above the highest value', () => {
    expect(niceScale([8100, 5200])).toEqual({ min: 0, max: 9000, ticks: [0, 3000, 6000, 9000] })
    expect(niceScale([58]).ticks).toEqual([0, 20, 40, 60])
    for (const top of [1, 7, 13, 99, 1234, 98_765, 5_000_001]) expect(niceScale([top]).max).toBeGreaterThanOrEqual(top)
  })
  it('gives days that lost money room below zero, and an empty period a flat line', () => {
    const s = niceScale([900, -250])
    expect(s.min).toBeLessThanOrEqual(-250)
    expect(s.ticks).toContain(0)
    expect(niceScale([])).toEqual({ min: 0, max: 1, ticks: [0] })
    expect(niceScale([0, 0]).ticks).toEqual([0])
  })
  it('labels the first and the last day, and no two labels too close', () => {
    expect(axisDays(0, 7)).toEqual([])
    expect(axisDays(1, 7)).toEqual([0])
    for (const n of [2, 7, 30, 90, 366]) {
      for (const room of [2, 4, 10]) {
        const days = axisDays(n, room)
        expect(days[0]).toBe(0)
        expect(days.at(-1)).toBe(n - 1)
        expect(days.length).toBeLessThanOrEqual(room)
        expect(new Set(days).size).toBe(days.length)
      }
    }
  })
})

describe('what a change says', () => {
  it('counts rates in points, and knows when less is good news', () => {
    expect(pointsDelta(0.86, 0.82)).toEqual({ value: 4, sign: 1, good: true })
    expect(pointsDelta(0.084, 0.182, true)).toEqual({ value: -9.8, sign: -1, good: true })
    expect(pointsDelta(0.2, 0.1, true)?.good).toBe(false)
    expect(pointsDelta(0.5, 0.5)).toEqual({ value: 0, sign: 0, good: null })
  })
  it('says nothing where one period has nothing to measure', () => {
    expect(pointsDelta(0.5, null)).toBeNull()
    expect(pointsDelta(undefined, 0.5)).toBeNull()
    expect(relativeDelta(10, 0)).toBeNull()
    // from a loss to a profit is not "minus 300%"
    expect(relativeDelta(200, -100)).toBeNull()
  })
  it('compares amounts by share or by difference', () => {
    expect(relativeDelta(118, 100)).toEqual({ value: 0.18, sign: 1, good: true })
    expect(amountDelta(300, 500, true)).toEqual({ value: -200, sign: -1, good: true })
  })
})

describe('findings', () => {
  it('leaves out rows with too few orders to mean anything', () => {
    const rows = [{ n: 'a', r: 0.5, size: 2 }, { n: 'b', r: 0.15, size: 73 }, { n: 'c', r: 0.05, size: 400 }, { n: 'd', r: null, size: 50 }]
    expect(extreme(rows, (x) => x.r, (x) => x.size)?.row.n).toBe('b')
    expect(extreme(rows, (x) => x.r, (x) => x.size, 10, 'min')?.row.n).toBe('c')
    expect(extreme([], () => 1, () => 1)).toBeNull()
  })
  it('counts the refusals that did not happen, only when there were fewer', () => {
    expect(savedRefusals(157 / 861, { delivered: 792, refused: 68 })).toEqual({ reached: 860, expected: 157, saved: 89 })
    expect(savedRefusals(0.05, { delivered: 80, refused: 20 })).toBeNull()
    expect(savedRefusals(null, { delivered: 80, refused: 20 })).toBeNull()
    expect(savedRefusals(0.2, { delivered: 0, refused: 0 })).toBeNull()
  })
})

const row = (provider: string, governorate: string | null, delivered: number, refused: number, more: Partial<CourierRow> = {}): CourierRow => ({
  provider, governorate, area: null, shipments: delivered + refused, delivered, refused, delivery_rate: delivered + refused ? delivered / (delivered + refused) : null, ...more,
})
describe('couriers', () => {
  it('puts the couriers of a place on one line and names the best', () => {
    const [cairo, aswan] = courierPlaces([row('bosta', 'C', 96, 4), row('mylerz', 'C', 45, 5), row('bosta', 'ASN', 3, 0)])
    expect(cairo).toMatchObject({ governorate: 'C', shipments: 150, refused: 9, best: { provider: 'bosta', rate: 0.96, lead: 6 } })
    // three parcels say nothing, however well they went
    expect(aswan!.best).toBeNull()
  })
  it('weighs averages by the parcels behind them', () => {
    const t = courierTotals([row('a', null, 90, 10, { avg_days_to_deliver: 2, fees: 100 }), row('b', null, 10, 0, { avg_days_to_deliver: 4, fees: 50 }), row('c', null, 0, 0, { avg_days_to_deliver: null })])
    expect(t.days).toBeCloseTo(2.2)
    expect(t.rate).toBeCloseTo(100 / 110)
    expect(t.fees).toBe(150)
    expect(courierTotals([])).toMatchObject({ shipments: 0, rate: null, days: null })
  })
  it('steps the map at 70, 75, 80 and 85, as the rate is printed', () => {
    expect([0.69, 0.7, 0.749, 0.8, 0.846, 0.85, 1].map(heatStep)).toEqual([0, 1, 2, 3, 4, 4, 4])
  })
  it('writes courier names', () => {
    expect(['bosta', 'jt', 'r2s_logistics'].map(courierName)).toEqual(['Bosta', 'J&T', 'R2s Logistics'])
  })
})

describe('ads', () => {
  it('adds ads up from their amounts, not from their rates', () => {
    const ad = { conversations: 10, orders: 4, delivered_orders: 2, delivered_revenue: 40_000, spend: 10_000, spend_complete: true }
    expect(adTotals([ad, { ...ad, spend: 0, delivered_revenue: 20_000, spend_complete: false }])).toMatchObject({ roas: 6, perDelivered: 2500, perConversation: 500, complete: false })
    expect(adTotals([])).toMatchObject({ roas: null, perDelivered: null, complete: true })
  })
  it('opens only https links', () => {
    expect(safeHttps('https://facebook.com/1')).toBe('https://facebook.com/1')
    for (const bad of ['http://x.test', 'javascript:alert(1)', 'https://a b', '', null, undefined]) expect(safeHttps(bad)).toBeUndefined()
  })
  it('lists each day that waits for a rate once, newest first', () => {
    const r = (day: string, spend_converted: number | null, currency = 'USD') => ({ day, currency, spend_converted })
    expect(missingRates([r('2026-12-20', null), r('2026-12-21', null), r('2026-12-20', null), r('2026-12-19', 5)])).toEqual([{ currency: 'USD', day: '2026-12-21' }, { currency: 'USD', day: '2026-12-20' }])
  })
})

describe('which reports a member sees', () => {
  const on = (off: Record<string, FeatureView> = {}) => (f: string): FeatureView => off[f] ?? 'on'
  const can = (...p: string[]) => (x: string) => p.includes(x)
  const owner = can('analytics.reports.view', 'analytics.performance.view', 'profit.finance.read', 'couriers.scorecard.view', 'team.supervision.view', 'team.quality.view', 'inbox.conversations.reply')
  it('an owner sees them all, in the order of the drawing', () => {
    expect(reportTabs(owner, on()).map((t) => t.id)).toEqual([...REPORTS])
  })
  it('a hidden feature has no tab; a locked one keeps it', () => {
    const ids = reportTabs(owner, on({ profit: 'hidden', couriers: 'locked' })).map((t) => t.id)
    expect(ids).not.toContain('profit')
    expect(ids).not.toContain('ads') // ads are priced by the profit feature
    expect(ids).toContain('couriers')
  })
  it('profit and ads need the permission to read money', () => {
    expect(reportTabs(can('analytics.reports.view'), on()).map((t) => t.id)).toEqual(['dashboard', 'confirmation', 'funnel', 'agents', 'campaigns', 'costs', 'results'])
  })
  it('an agent sees their own numbers and nothing of the shop', () => {
    const agent = can('analytics.performance.view', 'inbox.conversations.reply')
    expect(reportTabs(agent, on()).map((t) => t.id)).toEqual(['agents'])
    expect(teamPages(agent, on()).map((t) => t.id)).toEqual(['performance', 'quality'])
    expect(teamPages(agent, on({ supervision: 'hidden' })).map((t) => t.id)).toEqual(['performance'])
  })
  it('with the reports area off, the team tab leads to the live view', () => {
    expect(reportTabs(owner, on({ reports: 'hidden' })).find((t) => t.id === 'agents')?.to).toBe('/reports/agents/live')
  })
  it('every report page belongs to the feature that serves it', () => {
    expect(['/reports', '/reports/profit', '/reports/ads', '/reports/couriers', '/reports/confirmation', '/reports/agents', '/reports/agents/live', '/reports/agents/quality', '/results'].map(featureForPath)).toEqual(['reports', 'profit', 'ad_spend', 'couriers', 'orders', 'reports', 'supervision', 'supervision', null])
  })
})
