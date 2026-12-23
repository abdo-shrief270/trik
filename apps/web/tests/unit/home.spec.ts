import { describe, expect, it } from 'vitest'
import { dayPart, doNext, hourIn, orderNeeds, teamNow, waitParts, type NextOrder } from '../../layers/orders/utils/home'

const egp = (pounds: number) => ({ amount: pounds * 100, currency: 'EGP' })
const order = (id: string, over: Partial<NextOrder> = {}): NextOrder => ({ id, number: `#${id}`, status: 'confirming', stage: 'awaiting_customer', total: egp(500), risk_score: 20, waiting_seconds: 60, ...over })

describe('what an order needs from a person', () => {
  it('says the one thing that blocks it, the most urgent first', () => {
    expect(orderNeeds(order('1'))).toBeNull() // the customer has been asked: nothing to do
    expect(orderNeeds(order('1', { stage: 'new' }))).toBe('confirm')
    expect(orderNeeds(order('1', { stage: 'needs_call' }))).toBe('call')
    expect(orderNeeds(order('1', { deposit: { status: 'requested', due: egp(100) } }))).toBe('deposit_due')
    expect(orderNeeds(order('1', { deposit: { status: 'paid', due: egp(100) }, stage: 'needs_call' }))).toBe('deposit_paid')
    expect(orderNeeds(order('1', { address: { needs_fix: true }, deposit: { status: 'paid' } }))).toBe('fix_address')
    expect(orderNeeds(order('1', { hold: { reason: 'risk_hold' }, stage: 'needs_call' }))).toBe('held')
    expect(orderNeeds(order('1', { change_request: { status: 'pending' }, hold: { reason: 'risk_hold' } }))).toBe('review_change')
  })
  it('never offers work on an order that is closed', () => {
    for (const status of ['confirmed', 'shipped', 'delivered', 'cancelled', undefined]) expect(orderNeeds(order('1', { status, stage: 'new' }))).toBeNull()
  })
})

describe('doNext', () => {
  it('puts rescues first, then orders by kind and money at stake, then unread chats', () => {
    const list = doNext({
      orders: [order('small', { stage: 'new', total: egp(100) }), order('big', { stage: 'new', total: egp(5000) }), order('call', { stage: 'needs_call' }), order('waiting')],
      rescues: [{ id: 'r', order_id: 'shipped', order_number: '#9', status: 'needs_agent' }, { id: 'sent', order_id: 'x', status: 'sent' }],
      conversations: [{ id: 'c', unread_count: 2, contact: { id: 'p', name: 'Mona' } }, { id: 'read', unread_count: 0 }],
    })
    expect(list.map((i) => i.id)).toEqual(['rescue:r', 'order:call', 'order:big', 'order:small', 'chat:c'])
  })
  it('lists an order once, and stops at the limit', () => {
    expect(doNext({ orders: [order('1', { stage: 'new' }), order('1', { stage: 'new' })] })).toHaveLength(1)
    expect(doNext({ orders: Array.from({ length: 30 }, (_, i) => order(`${i}`, { stage: 'new' })) })).toHaveLength(7)
  })
  it('a very large order never outranks the next kind of work', () => {
    const list = doNext({ orders: [order('rich', { stage: 'new', total: egp(9_000_000), risk_score: 100 }), order('call', { stage: 'needs_call', total: egp(1) })] })
    expect(list[0]!.id).toBe('order:call')
  })
})

describe('home helpers', () => {
  it('greets by the shop clock', () => {
    expect([4, 5, 11, 12, 16, 17, 23].map(dayPart)).toEqual(['evening', 'morning', 'morning', 'afternoon', 'afternoon', 'evening', 'evening'])
    expect(hourIn('Africa/Cairo', new Date('2026-12-22T22:30:00Z'))).toBe(0)
    expect(hourIn('Asia/Riyadh', new Date('2026-12-22T05:00:00Z'))).toBe(8)
  })
  it('writes a wait in at most two units', () => {
    expect(waitParts(null)).toEqual([{ n: 0, unit: 'm' }])
    expect(waitParts(7200)).toEqual([{ n: 2, unit: 'h' }])
    expect(waitParts(90_061)).toEqual([{ n: 1, unit: 'd' }, { n: 1, unit: 'h' }])
  })
  it('lists me first, then who is online with the most chats', () => {
    const a = (user_id: string, status: string, open_conversations = 0) => ({ user_id, name: user_id, status, open_conversations })
    expect(teamNow([a('off', 'offline', 9), a('quiet', 'online', 1), a('me', 'away'), a('busy', 'online', 8)], 'me').map((x) => x.user_id)).toEqual(['me', 'busy', 'quiet', 'off'])
    expect(teamNow([a('1', 'online'), a('2', 'online')], null, 1)).toHaveLength(1)
  })
})
