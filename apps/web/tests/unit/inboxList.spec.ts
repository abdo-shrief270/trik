import { describe, expect, it } from 'vitest'
import { heldRows, scrollToRow, windowRange } from '../../layers/inbox/utils/list'
import { narrowingCount, parseChannels, savableFilters, stateFromFilters, viewFilters, viewFromQuery, viewQuery, wholeQueue, type InboxViewState } from '../../layers/inbox/utils/tools'

const base: InboxViewState = wholeQueue()

describe('windowRange', () => {
  it('draws the rows near the viewport and keeps the scroll height', () => {
    const r = windowRange(920, 460, 92, 1000, 2)
    expect(r).toEqual({ start: 8, end: 17, before: 8 * 92, after: (1000 - 17) * 92 })
    expect(r.before + (r.end - r.start) * 92 + r.after).toBe(1000 * 92)
  })
  it('starts at the top and never runs past the end', () => {
    expect(windowRange(0, 460, 92, 3)).toEqual({ start: 0, end: 3, before: 0, after: 0 })
    expect(windowRange(1e9, 460, 92, 100, 2).end).toBe(100)
    expect(windowRange(-50, 460, 92, 100, 0).start).toBe(0)
  })
  it('is empty for an empty list or an unmeasured row', () => {
    expect(windowRange(0, 400, 92, 0)).toEqual({ start: 0, end: 0, before: 0, after: 0 })
    expect(windowRange(0, 400, 0, 10)).toEqual({ start: 0, end: 0, before: 0, after: 0 })
  })
  it('a hundred thousand rows draw a few dozen', () => {
    const r = windowRange(4_000_000, 800, 92, 100_000)
    expect(r.end - r.start).toBeLessThan(40)
  })
})

describe('scrollToRow', () => {
  it('leaves a visible row alone, and scrolls just enough otherwise', () => {
    expect(scrollToRow(2, 0, 460, 92)).toBe(0)
    expect(scrollToRow(0, 300, 460, 92)).toBe(0)
    expect(scrollToRow(10, 0, 460, 92)).toBe(11 * 92 - 460)
  })
})

describe('heldRows', () => {
  const a = { id: 'a', n: 1 }
  const b = { id: 'b', n: 1 }
  it('keeps the order under the pointer, with fresh data, and counts what waits', () => {
    const { rows, waiting } = heldRows([a, b], [{ id: 'c', n: 1 }, { id: 'b', n: 2 }, { id: 'a', n: 1 }])
    expect(rows).toEqual([a, { id: 'b', n: 2 }])
    expect(waiting).toBe(1)
  })
  it('adds an older page at the end, where nothing moves', () => {
    const { rows, waiting } = heldRows([a, b], [{ id: 'new', n: 1 }, a, b, { id: 'old', n: 1 }])
    expect(rows.map((r) => r.id)).toEqual(['a', 'b', 'old'])
    expect(waiting).toBe(1)
  })
  it('keeps a row that left the list until the hold ends', () => {
    expect(heldRows([a, b], [b]).rows).toEqual([a, b])
  })
})

describe('the view in the URL', () => {
  it('round-trips every filter', () => {
    const s: InboxViewState = { queue: 'closed', tag: ['t1'], priority: ['urgent', 'low'], unread: true, team: ['none'], overdue: true, number: ['n1'], channel: ['instagram', 'webchat'], assignee: ['u1'], order: ['high_risk'], sort: 'oldest_waiting' }
    expect(viewFromQuery(viewQuery(s))).toEqual(s)
  })
  it('falls back to the open queue on anything odd', () => {
    expect(viewFromQuery({ f: 'nope', pr: 'x', ch: ['whatsapp'], un: 'yes' })).toEqual(base)
  })
  it('reads channels in the menu order and drops unknown ones', () => {
    expect(parseChannels('webchat,sms,whatsapp')).toEqual(['whatsapp', 'webchat'])
  })
})

describe('channel and teammate filters', () => {
  it('go to the list query', () => {
    expect(viewFilters({ ...base, channel: ['messenger', 'instagram'], assignee: ['u1'] })).toEqual({ status: 'open', assignee: 'u1', channel: 'instagram,messenger' })
  })
  it('the mine and unassigned queues win over a teammate', () => {
    expect(viewFilters({ ...base, queue: 'mine', assignee: ['u1'] }).assignee).toBe('me')
    expect(viewFilters({ ...base, queue: 'unassigned', assignee: ['u1'] }).assignee).toBe('unassigned')
    // an address that says both: the teammate is left out, so no chip promises what the list doesn't do
    expect(narrowingCount(viewFromQuery({ f: 'mine', as: 'u1' }))).toBe(0)
  })
  it('count as narrowing', () => {
    expect(narrowingCount({ ...base, channel: ['instagram'], assignee: ['u1'] })).toBe(2)
  })
  it('a saved view keeps the teammate and the channel', () => {
    const f = viewFilters({ ...base, channel: ['instagram'], assignee: ['u1'], tag: ['t'] })
    expect(savableFilters(f)).toEqual({ status: 'open', assignee: 'u1', tag: 't', channel: 'instagram' })
    expect(stateFromFilters(savableFilters(f)).state).toMatchObject({ queue: 'open', assignee: ['u1'], channel: ['instagram'] })
  })
})
