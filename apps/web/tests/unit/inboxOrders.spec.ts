import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  allowedOrder, eventLine, isEventMark, isPaymentMark, itemsChange, mergeActivity, orderChips, settledPayments, withOrderActivity,
  type ConversationOrder, type ConversationPayment, type OrderEvent,
} from '../../layers/inbox/utils/orders'
import { createCountsFeed } from '../../app/utils/countsFeed'
import { mergeConversations, refreshedList } from '../../layers/inbox/utils/inbox'
import { narrowingCount, sameView, savableFilters, stateFromFilters, stateFromView, viewFilters, viewFromQuery, viewQuery } from '../../layers/inbox/utils/tools'

const order = (over: Partial<ConversationOrder> = {}): ConversationOrder => ({
  id: 'o1', number: '#1048', status: 'confirming', delivery_status: null, courier: null, deposit: null, needs_deposit: false, needs_call: null, on_hold: false, risk: null, ...over,
})
const f = { number: (n: string) => n.replace('#', ''), money: (m: { amount: number }) => String(m.amount / 100), callReason: (r: string) => `call.${r}` }
const chips = (o: ConversationOrder | null | undefined) => orderChips(o, f).map((c) => c.text ?? c.key)
const due = { amount: 20000, currency: 'EGP' }

describe('the order on a conversation row', () => {
  it('shows nothing without permission, and says so when there is no order', () => {
    expect(orderChips(undefined, f)).toEqual([])
    expect(chips(null)).toEqual(['inbox.row.noOrder'])
  })
  it('puts the number first, then where it stands', () => {
    expect(chips(order())).toEqual(['#1048', 'order.status.confirming'])
    expect(chips(order({ status: 'awaiting_deposit', needs_deposit: true, deposit: { status: 'requested', due }, risk: { score: 72, band: 'high' } }))).toEqual(['#1048', 'order.status.awaiting_deposit', 'inbox.row.risk'])
    expect(chips(order({ needs_deposit: true, deposit: { status: 'requested', due } }))).toEqual(['#1048', 'order.status.confirming', 'powerups.flag.depositDue'])
    expect(chips(order({ deposit: { status: 'paid', due } }))).toEqual(['#1048', 'inbox.row.depositPaid'])
    expect(chips(order({ status: 'shipped', courier: 'Bosta' }))).toEqual(['#1048', 'inbox.row.shippedBy'])
    expect(chips(order({ status: 'shipped', courier: 'Bosta', delivery_status: 'failed_attempt' }))).toEqual(['#1048', 'inbox.byOrder.delivery_issue'])
  })
  it('is lime only for a confirmed order', () => {
    expect(orderChips(order({ status: 'confirmed' }), f)[1]).toMatchObject({ tone: 'trik', key: 'ui.trikd' })
    for (const status of ['new', 'confirming', 'awaiting_deposit', 'ready_to_ship', 'shipped'] as const) expect(orderChips(order({ status }), f).some((c) => c.tone === 'trik')).toBe(false)
  })
  it('keeps the risk for orders that can still be refused, and never shows a low one', () => {
    expect(chips(order({ risk: { score: 20, band: 'low' } }))).not.toContain('inbox.row.risk')
    expect(chips(order({ status: 'shipped', risk: { score: 90, band: 'high' } }))).not.toContain('inbox.row.risk')
    expect(orderChips(order({ risk: { score: 48, band: 'medium' } }), f).at(-1)).toMatchObject({ tone: 'warn', params: { n: '48' } })
  })
  it('says a call and a hold, but a held high risk once', () => {
    expect(chips(order({ needs_call: 'no_reply', on_hold: true }))).toEqual(['#1048', 'order.status.confirming', 'call.no_reply', 'powerups.flag.held'])
    expect(chips(order({ needs_call: 'risk_hold', on_hold: true }))).toEqual(['#1048', 'order.status.confirming', 'call.risk_hold'])
  })
})

describe('the order filter and the sort', () => {
  const state = viewFromQuery({ f: 'open', or: 'high_risk', so: 'waiting' })
  it('live in the address and go to the list', () => {
    expect(viewFilters(state)).toEqual({ status: 'open', order: 'high_risk', sort: 'oldest_waiting' })
    expect(viewQuery(state)).toMatchObject({ or: 'high_risk', so: 'waiting' })
    expect(viewFromQuery({ or: 'nope', so: 'x' })).toMatchObject({ order: [], sort: null })
    expect(narrowingCount(state)).toBe(2)
  })
  it('a saved view keeps the order in its filters, and the sort beside them', () => {
    const f = viewFilters(state)
    expect(savableFilters(f)).toEqual({ status: 'open', order: 'high_risk' })
    const saved = { filters: savableFilters(f), sort: 'oldest_waiting' }
    expect(stateFromView(saved).state).toMatchObject({ order: ['high_risk'], sort: 'oldest_waiting' })
    expect(sameView(saved, f)).toBe(true)
    // the same filters, newest first, are another list
    expect(sameView({ ...saved, sort: 'newest' }, f)).toBe(false)
    expect(sameView({ filters: { status: 'open' }, sort: 'newest' }, { status: 'open' })).toBe(true)
    expect(stateFromFilters({ status: 'open', order: 'no_reply' }).state.order).toEqual(['no_reply'])
  })
  it('asks only for what this person may use', () => {
    expect(allowedOrder('any', { orders: false, risk: true })).toBeNull()
    expect(allowedOrder('high_risk', { orders: true, risk: false })).toBeNull()
    expect(allowedOrder('no_reply', { orders: true, risk: false })).toBe('no_reply')
  })
})

describe('refreshing the list', () => {
  const c = (id: string, at: string, waiting?: string) => ({ id, last_message: { at }, response: { awaiting_since: waiting ?? null } })
  it('newest first: rows that left the first page go, later pages stay', () => {
    expect(refreshedList([c('b', '12'), c('a', '10')], [c('gone', '11'), c('a', '10'), c('old', '05')], 'newest', true).map((x) => x.id)).toContain('old')
    expect(refreshedList([c('b', '12'), c('a', '10')], [c('gone', '11'), c('old', '05')], 'newest', true).map((x) => x.id)).not.toContain('gone')
  })
  it('longest wait first: ordered by the wait, and nobody already answered stays', () => {
    const day = (h: number) => `2026-12-23T${String(h).padStart(2, '0')}:00:00Z`
    const first = [c('a', day(9), day(1)), c('b', day(10), day(3))]
    const loaded = [c('a', day(9), day(1)), c('answered', day(8), day(2)), c('b', day(10), day(3)), c('later', day(7), day(5))]
    expect(refreshedList(first, loaded, 'oldest_waiting', true).map((x) => x.id)).toEqual(['a', 'b', 'later'])
    expect(refreshedList(first, loaded, 'oldest_waiting', false).map((x) => x.id)).toEqual(['a', 'b'])
    expect(mergeConversations([c('x', day(1), day(4))], [c('y', day(9), day(2))], 'oldest_waiting').map((x) => x.id)).toEqual(['y', 'x'])
  })
})

const event = (over: Partial<OrderEvent>): OrderEvent => ({ id: 'e1', type: 'created', order_id: 'o1', order_number: '#1048', actor_id: null, data: {}, at: '2026-12-23T10:00:00Z', ...over })
const payment = (over: Partial<ConversationPayment> = {}): ConversationPayment => ({ id: 'p1', order_id: 'o1', method: 'link', purpose: 'deposit', provider: 'paymob', amount: due, status: 'open', message_id: null, expires_at: null, paid_at: null, at: '2026-12-23T11:00:00Z', ...over })
const money = (n: number) => `EGP ${n / 100}`

describe('order events between the messages', () => {
  it('says what one change did', () => {
    const item = (variant: string, quantity = 1) => ({ items: [{ title: 'Dress', variant, quantity }] })
    expect(itemsChange(item('M'), item('L'))).toEqual({ kind: 'variant', title: 'Dress', from: 'M', to: 'L' })
    expect(itemsChange(item('M'), item('M', 2))).toEqual({ kind: 'quantity', title: 'Dress', from: '1', to: '2' })
    expect(itemsChange(item('M'), item('L', 2))).toBeNull()
    expect(itemsChange(item('M').items, item('L').items)?.kind).toBe('variant')
    expect(itemsChange(null, item('L'))).toBeNull()
    expect(eventLine(event({ type: 'items_changed', data: {} }), money)?.key).toBe('inbox.event.items_changed')
  })
  it('names the score and the limit of a risk action', () => {
    expect(eventLine(event({ type: 'risk_action', data: { action: 'deposit', score: 72, threshold: 60 } }), money)).toMatchObject({ key: 'inbox.event.risk_deposit', params: { score: '72', limit: '60' } })
    expect(eventLine(event({ type: 'risk_action', data: { action: 'deposit' } }), money)?.key).toBe('inbox.event.risk_deposit_plain')
    expect(eventLine(event({ type: 'risk_action', data: { action: 'new-thing' } }), money)).toBeNull()
  })
  it('never prints a raw code', () => {
    expect(eventLine(event({ type: 'status_changed', data: { to: 'mystery' } }), money)).toBeNull()
    expect(eventLine(event({ type: 'delivery_status', data: { status: 'mystery' } }), money)).toBeNull()
    expect(eventLine(event({ type: 'brand_new' as OrderEvent['type'] }), money)).toBeNull()
  })
  it('stands in time order, once: not beside a payment card or the "created from this chat" line', () => {
    const messages = [{ id: 'm2', created_at: '2026-12-23T12:00:00Z' }, { id: 'm1', created_at: '2026-12-23T09:00:00Z' }]
    const events = [event({ id: 'a' }), event({ id: 'b', type: 'deposit_requested' }), event({ id: 'c', type: 'payment_link_sent', data: { link_id: 'p1' } }), event({ id: 'd', type: 'needs_call', at: '2026-12-23T10:30:00Z' })]
    const all = withOrderActivity(messages, events, [payment()], { marked: new Set(['o1']), carried: new Set() })
    expect(all.map((x) => x.id)).toEqual(['m2', 'payment-p1', 'event-d', 'm1'])
    expect(all.filter(isPaymentMark)).toHaveLength(1)
    expect(all.filter(isEventMark)).toHaveLength(1)
  })
  it('puts a payment under its message when that message is loaded', () => {
    const messages = [{ id: 'm1', created_at: '2026-12-23T09:00:00Z' }]
    expect(withOrderActivity(messages, [], [payment({ message_id: 'm1' })], { marked: new Set(), carried: new Set(['m1']) })).toEqual(messages)
    expect(withOrderActivity(messages, [], [payment({ message_id: 'older' })], { marked: new Set(), carried: new Set(['m1']) })).toHaveLength(2)
  })
  it('a payment on an older page follows the event that settled it', () => {
    const paid = event({ type: 'paid_online', data: { link_id: 'p1' }, at: '2026-12-23T12:00:00Z' })
    expect(settledPayments([payment()], [paid])[0]!.status).toBe('paid')
    expect(settledPayments([payment({ status: 'cancelled' })], [paid])[0]!.status).toBe('cancelled')
    expect(settledPayments([payment({ id: 'p2' })], [paid])[0]!.status).toBe('open')
  })
  it('a refresh replaces its own span and keeps older pages', () => {
    const old = event({ id: 'old', at: '2026-12-20T00:00:00Z' })
    const stale = event({ id: 'stale', at: '2026-12-23T10:00:00Z' })
    const fresh = event({ id: 'new', at: '2026-12-23T11:00:00Z' })
    expect(mergeActivity([old, stale], [fresh], '2026-12-22T00:00:00Z').map((e) => e.id)).toEqual(['new', 'old'])
    expect(mergeActivity([old], [fresh], null).map((e) => e.id)).toEqual(['new'])
    // the page starts after its oldest message: what happened in that very second is on the older page, and stays
    expect(mergeActivity([old], [fresh], old.at).map((e) => e.id)).toEqual(['new', 'old'])
  })
})

describe('when the side panel asks for its numbers', () => {
  beforeEach(() => void vi.useFakeTimers())
  afterEach(() => void vi.useRealTimers())

  it('asks soon after an event, and once more when the short-lived answer has expired', async () => {
    const ask = vi.fn(async () => 5_000)
    const feed = createCountsFeed(ask)
    feed.restart()
    await vi.advanceTimersByTimeAsync(0)
    expect(ask).toHaveBeenCalledTimes(1)
    // the first answer may have been kept since before a change: once more when it has run out, then quiet
    await vi.advanceTimersByTimeAsync(4_900)
    expect(ask).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(60_000)
    expect(ask).toHaveBeenCalledTimes(2)
    feed.poke()
    await vi.advanceTimersByTimeAsync(300)
    expect(ask).toHaveBeenCalledTimes(3)
    await vi.advanceTimersByTimeAsync(5_000)
    expect(ask).toHaveBeenCalledTimes(4)
    await vi.advanceTimersByTimeAsync(60_000)
    expect(ask).toHaveBeenCalledTimes(4)
    feed.stop()
  })
  it('a storm of events is one request per span, never two at once', async () => {
    let open = 0
    let most = 0
    const ask = vi.fn(async () => {
      most = Math.max(most, ++open)
      await new Promise((r) => setTimeout(r, 800))
      open--
      return 5_000
    })
    const feed = createCountsFeed(ask)
    for (let i = 0; i < 200; i++) {
      feed.poke()
      await vi.advanceTimersByTimeAsync(100)
    }
    expect(most).toBe(1)
    expect(ask.mock.calls.length).toBeLessThanOrEqual(5)
    expect(ask.mock.calls.length).toBeGreaterThanOrEqual(4)
    feed.stop()
  })
  it('another workspace is asked for as soon as the request on its way is back', async () => {
    const ask = vi.fn(async () => {
      await new Promise((r) => setTimeout(r, 200))
      return 5_000
    })
    const feed = createCountsFeed(ask)
    feed.restart()
    await vi.advanceTimersByTimeAsync(50)
    feed.restart()
    await vi.advanceTimersByTimeAsync(200)
    expect(ask).toHaveBeenCalledTimes(2)
    feed.stop()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(ask).toHaveBeenCalledTimes(2)
  })
})
