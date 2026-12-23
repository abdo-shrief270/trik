import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { asEvent } from '../../app/utils/realtime'
import { RESCUE_VIEWS, RETURN_REASONS, RETURN_STATUSES, RETURN_VIEWS, closesSoon, photosOk, rescheduleDays, rescueAction, rescueView, returnActions, returnBody, returnSteps, returnTone } from '../../layers/orders/utils/returns'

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
