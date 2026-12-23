import { describe, expect, it } from 'vitest'
import type { ContactProfile } from '../../layers/contacts/utils/customers'
import { candidatePairs, mergeDifferences, mergeErrorKey, mergeRows, mergeState, mergeWarnings, pairAfter, pairBeside, suggestKeeper, undoHoursLeft } from '../../layers/inbox/utils/merge'
import { isBlocked, openOrders, reasonError, teamFlag, trikFlags } from '../../layers/inbox/utils/customerSafety'

const consent = (marketing: 'granted' | 'revoked' | 'none') => ({ states: [{ channel: 'whatsapp', purpose: 'marketing', status: marketing, changed_at: '2026-12-12T00:00:00Z' }], may_receive: { marketing: marketing === 'granted', utility: true } })
const person = (over: Record<string, unknown> = {}) => ({
  id: 'a', name: 'Mona', phone: '201000000048', email: null, language: 'ar', attributes: {}, first_seen_at: '2026-03-03T00:00:00Z', last_seen_at: null, updated_at: null, blocked: null, flags: [], conversations: [{ id: 'c' }],
  value: { counts: { orders: 5, open: 1 } }, consent: consent('granted'), ...over,
}) as unknown as ContactProfile
const row = (rows: ReturnType<typeof mergeRows>, id: string) => rows.find((r) => r.id === id)

describe('merging two customers', () => {
  const keeper = person()
  const other = person({ id: 'b', name: 'Mona A.', phone: '201100000148', email: 'mona@example.test', first_seen_at: '2026-12-12T00:00:00Z', value: { counts: { orders: 1, open: 0 } }, consent: consent('revoked') })
  it('suggests the one with more orders, then the older one', () => {
    expect(suggestKeeper(other, keeper)).toBe('b')
    expect(suggestKeeper(person({ first_seen_at: '2026-05-01T00:00:00Z' }), person())).toBe('b')
  })
  it('fills blanks, adds orders and folds the two chats into one', () => {
    const rows = mergeRows(keeper, other)
    expect(row(rows, 'phone')).toMatchObject({ after: '201000000048', note: 'phoneAlso' })
    expect(row(rows, 'email')).toMatchObject({ after: 'mona@example.test', origin: 'filled' })
    expect(row(rows, 'orders')?.after).toEqual({ orders: 6, open: 1 })
    expect(row(rows, 'conversations')).toMatchObject({ after: 1, note: 'folded' })
  })
  it('carries an opt-out over, never an opt-in', () => {
    expect(row(mergeRows(keeper, other), 'marketing')).toMatchObject({ after: 'revoked', note: 'optOutCarries' })
    expect(row(mergeRows(person({ consent: consent('none') }), person({ id: 'b' })), 'marketing')).toMatchObject({ after: 'none', note: 'optInStays' })
    expect(mergeWarnings(keeper, other)).toEqual([{ code: 'optOut', purpose: 'marketing', at: '2026-12-12T00:00:00Z' }])
    expect(mergeWarnings(keeper, person({ id: 'b', blocked: { at: 'x' } }))).toEqual([{ code: 'blockCarries' }])
  })
  it('leaves out what the role cannot see', () => {
    const rows = mergeRows(person({ value: null, consent: null }), person({ id: 'b', value: null, consent: null }))
    expect(row(rows, 'orders')).toBeUndefined()
    expect(row(rows, 'marketing')).toBeUndefined()
    expect(mergeDifferences(rows).differing.every((r) => r.differs)).toBe(true)
  })
})

describe('past merges and walking the pairs', () => {
  const now = Date.parse('2026-12-23T10:00:00Z')
  it('can be undone until the clock passes, whatever the list said', () => {
    expect(mergeState({ can_undo: true, undo_until: '2026-12-24T08:00:00Z', undone_at: null }, now)).toBe('undoable')
    expect(mergeState({ can_undo: true, undo_until: '2026-12-23T09:00:00Z', undone_at: null }, now)).toBe('expired')
    expect(mergeState({ can_undo: false, undo_until: '2026-12-24T08:00:00Z', undone_at: 'x' }, now)).toBe('undone')
    expect(undoHoursLeft('2026-12-24T08:00:00Z', now)).toBe(22)
    expect(undoHoursLeft('2026-12-23T10:05:00Z', now)).toBe(1)
  })
  it('goes to the next pair, or the last one left', () => {
    const p = [{ id: '1' }, { id: '2' }, { id: '3' }]
    expect(pairAfter(p, '2')).toBe('3')
    expect(pairAfter(p, '3')).toBe('2')
    expect(pairAfter([{ id: '1' }], '1')).toBeNull()
    expect(pairBeside(p, '1', -1)).toBe('1')
    expect(pairBeside(p, null, 1)).toBe('1')
  })
  it('lists a customer\'s candidates best first, without themselves', () => {
    const me = { id: 'a', name: 'A', phone: null }
    expect(candidatePairs(me, [{ contact: me, reasons: ['name'], score: 90 }, { contact: { ...me, id: 'b' }, reasons: ['name'], score: 30 }, { contact: { ...me, id: 'c' }, reasons: ['email', 'phone'], score: 60 }]).map((p) => [p.id, p.reasons])).toEqual([['c', ['phone', 'email']], ['b', ['name']]])
  })
  it('has its own words for the API\'s refusals', () => {
    expect(mergeErrorKey({ code: 'merge-undo-expired', status: 409 })).toBe('customerSafety.errors.undoExpired')
    expect(mergeErrorKey({ code: 'not-found', status: 404 })).toBe('customerSafety.errors.gone')
    expect(mergeErrorKey({ code: 'rate-limited', status: 429 })).toBeNull()
  })
})

describe('block and flag', () => {
  it('needs a reason for a flag only, up to 500 characters', () => {
    expect(reasonError('flag', '  ')).toBe('required')
    expect(reasonError('block', '')).toBeNull()
    expect(reasonError('block', 'ا'.repeat(501))).toBe('tooLong')
  })
  it('tells the team\'s flag from Trik\'s, and which orders a block leaves open', () => {
    const flags = [{ code: 'refusals' }, { code: 'manual' }] as never
    expect(teamFlag({ flags })?.code).toBe('manual')
    expect(trikFlags({ flags }).map((f) => f.code)).toEqual(['refusals'])
    expect(isBlocked({ blocked: null })).toBe(false)
    expect(openOrders([{ status: 'delivered' }, { status: 'confirming' }]).length).toBe(1)
  })
})
