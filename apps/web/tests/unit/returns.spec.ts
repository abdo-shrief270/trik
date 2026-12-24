import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { asEvent } from '../../app/utils/realtime'
import { laterPages, RESCUE_VIEWS, RETURN_REASONS, RETURN_STATUSES, RETURN_VIEWS, closesSoon, photosOk, rescheduleDays, rescueAction, rescueView, returnActions, returnBody, returnSteps, returnTone, returnFiltersFrom, returnViewCount } from '../../layers/orders/utils/returns'

type Tree = { [k: string]: string | Tree }
const has = (path: string) => [ar, en].forEach((l) => expect(path.split('.').reduce<unknown>((o, k) => (o as Tree)?.[k], l), path).toBeTypeOf('string'))

describe('returns', () => {
  it('offers only what the API accepts from each status', () => {
    expect(returnActions('requested')).toEqual(['approve', 'reject', 'cancel'])
    expect(returnActions('approved')).toEqual(['pickup', 'receive', 'cancel'])
    expect(returnActions('received')).toEqual(['resolve'])
    for (const done of ['refunded', 'exchanged', 'closed', 'rejected', 'cancelled', undefined]) expect(returnActions(done)).toEqual([])
  })
  it('shows where it stands', () => {
    expect(returnSteps('requested').map((s) => s.state)).toEqual(['done', 'current', 'next', 'next', 'next'])
    expect(returnSteps('refunded').every((s) => s.state === 'done')).toBe(true)
    expect(returnSteps('rejected').map((s) => s.state)).toEqual(['done', 'stopped', 'next', 'next', 'next'])
  })
  it('has words for every status, view, reason, action and step', () => {
    RETURN_STATUSES.forEach((s) => { has(`returns.status.${s}`); expect(returnTone(s)).toBeTruthy(); returnActions(s).forEach((a) => { has(`returns.act.${a}`); has(`returns.done.${a}`) }) })
    RETURN_VIEWS.forEach((v) => has(`returns.view.${v}`))
    RETURN_REASONS.forEach((r) => has(`returns.reason.${r}`))
    RESCUE_VIEWS.forEach((v) => { has(`returns.rescue.view.${v}`); has(`returns.rescue.empty.${v}`) })
    returnSteps('requested').forEach((s) => has(`returns.step.${s.id}`))
  })
  it('sends the ticked items, never more than ordered, and nothing for the whole order', () => {
    const items = [{ title: 'Dress', quantity: 2 }, { title: 'Scarf', quantity: 1 }]
    const draft = { kind: 'return' as const, reason_code: 'size' as const, reason: ' tight ' }
    expect(returnBody({ ...draft, quantities: [2, 1] }, items)).toEqual({ kind: 'return', reason_code: 'size', reason: 'tight' })
    expect(returnBody({ ...draft, quantities: [9, 0] }, items)?.items).toEqual([{ title: 'Dress', quantity: 2 }])
    expect(returnBody({ ...draft, quantities: [0, 0] }, items)).toBeNull()
  })
  it('takes up to five photos of the right kind', () => {
    const jpg = { type: 'image/jpeg' }
    expect(photosOk([])).toBe(true)
    expect(photosOk(Array(5).fill(jpg))).toBe(true)
    expect(photosOk(Array(6).fill(jpg))).toBe(false)
    expect(photosOk([{ type: 'image/svg+xml' }])).toBe(false)
  })
  it('hears when one moves on', () => expect(asEvent({ type: 'return.updated', return_id: 'r', order_id: 'o', status: 'approved' })).not.toBeNull())
})

describe('delivery rescue', () => {
  it('sorts a rescue into the view and the button it needs', () => {
    expect(rescueView('needs_agent')).toBe('needs_agent')
    expect(rescueView('awaiting_address')).toBe('waiting')
    expect(rescueView('address_updated')).toBe('rescued')
    expect(rescueView('expired')).toBeNull()
    expect(rescueAction({ status: 'needs_agent', answer: 'address' })).toBe('fix_address')
    expect(rescueAction({ status: 'needs_agent', answer: null })).toBe('reschedule')
    expect(rescueAction({ status: 'sent', answer: 'date' })).toBeNull()
  })
  it('asks for tomorrow to 14 days ahead, across a year end', () => expect(rescheduleDays('2026-12-23')).toEqual({ min: '2026-12-24', max: '2027-01-06' }))
  it('warns in the last twelve hours', () => {
    const now = Date.parse('2026-12-23T10:00:00Z')
    expect(closesSoon('2026-12-23T16:00:00Z', now)).toBe(true)
    expect(closesSoon('2026-12-24T16:00:00Z', now)).toBe(false)
    expect(closesSoon(null, now)).toBe(false)
  })
})

describe('a live update of a list with several pages loaded', () => {
  const r = (id: string, day: number, status = 'sent') => ({ id, status, created_at: `2026-12-${String(day).padStart(2, '0')}T00:00:00Z` })
  it('keeps the later pages and the place to go on from, and drops what left the first page', () => {
    const before = { rows: [r('a', 20), r('gone', 19), r('b', 18), r('c', 10)], cursors: { sent: 'page3' } }
    expect(laterPages(before, { pages: [{ status: 'sent', data: [r('a', 20), r('b', 18)] }], next: { sent: 'page2' } })).toEqual({ rows: [r('c', 10)], cursors: { sent: 'page3' } })
  })
  it('judges each status by its own page', () => {
    const before = { rows: [r('a', 20), r('b', 5, 'scheduled'), r('c', 10)], cursors: {} }
    const fresh = { pages: [{ status: 'sent', data: [r('a', 20)] }, { status: 'scheduled', data: [r('b', 5, 'scheduled')] }], next: { sent: 'page2' } }
    expect(laterPages(before, fresh)).toEqual({ rows: [r('c', 10)], cursors: {} })
    expect(laterPages({ rows: [r('a', 20)], cursors: { sent: 'page2' } }, { pages: [fresh.pages[0]!], next: { sent: 'other' } }).cursors).toEqual({ sent: 'other' })
  })
})

describe('the returns list\'s views and filters', () => {
  it('reads the address and leaves out what it does not know', () => {
    expect(returnFiltersFrom({ kind: 'exchange', reason: 'size', courier: ' Bosta ' })).toEqual({ kind: 'exchange', reason: 'size', courier: 'Bosta' })
    expect(returnFiltersFrom({ kind: 'x', reason: ['size'], courier: 'y'.repeat(61) })).toEqual({ kind: null, reason: null, courier: null })
  })
  it('counts a view, and says nothing before the counts are here', () => {
    const counts = { open: 4, status: { requested: 3, approved: 1, refunded: 6 } }
    expect([returnViewCount('open', counts), returnViewCount('all', counts), returnViewCount('refunded', counts), returnViewCount('rejected', counts), returnViewCount('open', null)]).toEqual([4, 10, 6, 0, null])
  })
})
