import { describe, expect, it } from 'vitest'
import {
  agentScores, bpToPercent, clockOffset, itemKeys, loadTone, minutesSince, monthElapsed, monthRange, paceTone, percentToBp, reviewScore, scoreTone, shiftMonth, shiftUntil, sortLive, waitingFor,
} from '../../layers/team/utils/team'

const agent = (user_id: string, oldest_awaiting_since: string | null, awaiting_reply = 0, status = 'online') => ({ user_id, oldest_awaiting_since, awaiting_reply, status, on_shift: true, open_conversations: 1, effective_capacity: 10 })

describe('the live view', () => {
  it('puts the longest wait first, then who is here', () => {
    const list = [agent('off', null, 0, 'offline'), agent('new', '2026-12-23T10:20:00Z', 5), agent('idle', null), agent('old', '2026-12-23T10:00:00Z', 1)]
    expect(sortLive(list).map((a) => a.user_id)).toEqual(['old', 'new', 'idle', 'off'])
    expect(list[0]!.user_id).toBe('off') // the list it was given stays as it was
  })
  it('counts whole minutes and never below zero', () => {
    const now = Date.parse('2026-12-23T10:22:40Z')
    expect(minutesSince('2026-12-23T10:00:00Z', now)).toBe(22)
    expect(minutesSince('2026-12-23T11:00:00Z', now)).toBe(0)
    expect(minutesSince(null, now)).toBeNull()
    expect(minutesSince('soon', now)).toBeNull()
  })
  it('counts on the server clock when this computer is off, and ignores the network', () => {
    const now = Date.parse('2026-12-23T10:00:00Z')
    expect(clockOffset('2026-12-23T10:12:00Z', now)).toBe(720_000)
    expect(clockOffset('2026-12-23T09:00:00Z', now)).toBe(-3_600_000)
    expect([clockOffset('2026-12-23T10:00:20Z', now), clockOffset(undefined, now), clockOffset('soon', now)]).toEqual([0, 0, 0])
  })
  it('warns near the limit, and has none to pass without one', () => {
    expect([loadTone(7, 10), loadTone(9, 10), loadTone(11, 10), loadTone(50, null)]).toEqual(['indigo', 'warning', 'danger', 'indigo'])
  })
  it('knows when the shift someone is in ends', () => {
    const shift = { wed: [{ from: '09:00', to: '13:00' }, { from: '16:00', to: '24:00' }] }
    expect(shiftUntil(shift, { day: '2026-12-23', time: '12:59' })).toBe('13:00')
    expect(shiftUntil(shift, { day: '2026-12-23', time: '13:00' })).toBeNull()
    expect(shiftUntil(shift, { day: '2026-12-23', time: '23:30' })).toBe('24:00')
    expect(shiftUntil(shift, { day: '2026-12-24', time: '10:00' })).toBeNull()
    expect(shiftUntil(null, { day: '2026-12-23', time: '10:00' })).toBeNull()
  })
  it('lists only the customers who wait, longest first', () => {
    const c = (id: string, awaiting_since: string | null) => ({ id, response: { awaiting_since } })
    expect(waitingFor([c('b', '2026-12-23T10:10:00Z'), c('none', null), c('a', '2026-12-23T10:00:00Z'), { id: 'x', response: null }]).map((x) => (x as { id: string }).id)).toEqual(['a', 'b'])
  })
})

describe('quality', () => {
  const items = [{ key: 'a', label: 'A', weight: 1 }, { key: 'b', label: 'B', weight: 3 }, { key: 'c', label: 'C' }]
  it('scores the weight met out of the weight that applies, as the API does', () => {
    expect(reviewScore(items, { a: false, b: true, c: null })).toEqual({ met: 3, of: 4, score: 75, open: 0 })
    expect(reviewScore(items, { a: null, b: null, c: null }).score).toBeNull()
    expect(reviewScore(items, { b: true })).toMatchObject({ score: 100, open: 2 })
  })
  it('averages by the reviews in each week', () => {
    const s = agentScores([{ agent_id: 'n', period: '2026-12-14', reviews: 1, average: 60 }, { agent_id: 'n', period: '2026-12-07', reviews: 3, average: 100 }]).get('n')!
    expect(s.average).toBe(90)
    expect(s.trend.map((t) => t.value)).toEqual([100, 60])
  })
  it('names good, middling and poor', () => expect([92, 85, 78, 69].map(scoreTone)).toEqual(['ok', 'ok', 'warn', 'bad']))
  it('keeps the keys of old items and gives new ones their own', () => {
    expect(itemKeys([{ key: 'item_1' }, {}, { key: 'greet' }, {}])).toEqual(['item_1', 'item_2', 'greet', 'item_3'])
  })
})

describe('targets', () => {
  it('marks the days that are over in this month, and nothing in another', () => {
    expect(monthElapsed('2026-12', '2026-12-22')).toMatchObject({ day: 21, days: 31 })
    expect(monthElapsed('2026-12', '2026-12-01').share).toBe(0) // nobody is behind on the first morning
    expect(monthElapsed('2026-11', '2026-12-22').share).toBe(1)
    expect(monthElapsed('2027-01', '2026-12-22').share).toBe(0)
    expect(monthElapsed('2028-02', '2028-02-29')).toMatchObject({ day: 28, days: 29, share: 28 / 29 })
  })
  it('judges pace against the month, not against the target alone', () => {
    expect([paceTone(0.78, 0.71), paceTone(0.66, 0.71), paceTone(0.4, 0.71), paceTone(null, 0.71), paceTone(0, 0)]).toEqual(['success', 'warning', 'danger', 'indigo', 'indigo'])
  })
  it('moves by months across a year', () => {
    expect([shiftMonth('2026-12', 1), shiftMonth('2026-01', -1), shiftMonth('2026-12', -12)]).toEqual(['2027-01', '2025-12', '2025-12'])
    expect(monthRange('2026-02')).toEqual({ from: '2026-02-01', to: '2026-02-28' })
  })
  it('reads a commission rate without a float', () => {
    expect(['1', '1.5', '0,25', '100', ''].map(percentToBp)).toEqual([100, 150, 25, 10_000, 0])
    expect(['101', '-1', '1.555', 'abc'].map(percentToBp)).toEqual([null, null, null, null])
    expect(bpToPercent(150)).toBe('1.5')
  })
})
