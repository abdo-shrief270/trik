import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { asEvent } from '../../app/utils/realtime'
import { shortcutKey } from '../../app/utils/shortcuts'
import { RUN_STATUSES, eventView } from '../../layers/confirmations/utils/board'
import { isOrderMark, withOrderMarks } from '../../layers/inbox/utils/inbox'
import {
  CHANGE_KINDS, CHANGE_STATUSES, DELIVERY_STATUSES, MESSAGE_KINDS, MESSAGE_REASONS, MESSAGE_STATUSES, OPS_ERROR_CODES, RATINGS,
  approveBody, attemptKeys, keyedAttempts, canCancel, canResendConfirmation, changeDraft, changeTone, courierBody, courierForm, deliveryAdds, deliverySteps, deliveryTone, draftItems, draftPrefill,
  isOpenChange, itemsBody, itemsOf, keepsKey, deliveryMessageView, minorToText, needsDecision, nextStep, opsErrorKeys, readyToShip, safeUrl, validateCourierForm, validateItems,
} from '../../layers/orders/utils/ops'

type Tree = { [k: string]: string | Tree }
const at = (tree: Tree, path: string): unknown => path.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Tree)[k] : undefined), tree)
const both = (path: string) => [ar, en].forEach((l, i) => expect(at(l as Tree, path), `${i ? 'en' : 'ar'}: ${path}`).toBeTypeOf('string'))

describe('order-ops error messages', () => {
  it('has Arabic and English copy for every code the API answers', () => {
    for (const code of [...OPS_ERROR_CODES, 'unknown-provider', 'items-invalid', 'review-link', 'template-name']) both(`ops.errors.${code}`)
  })

  it('tries the most specific message first, then the orders and inbox copy', () => {
    expect(opsErrorKeys({ status: 409, code: 'order-not-editable' })[0]).toBe('ops.errors.order-not-editable')
    expect(opsErrorKeys({ status: 409, code: 'change-request-closed' })[0]).toBe('ops.errors.change-request-closed')
    expect(opsErrorKeys({ status: 422, code: 'items-required' })[0]).toBe('ops.errors.items-required')
    expect(opsErrorKeys({ status: 409, code: 'order-not-ready' })[0]).toBe('ops.errors.order-not-ready')
    expect(opsErrorKeys({ status: 502, code: 'courier-unavailable' })[0]).toBe('ops.errors.courier-unavailable')
    expect(opsErrorKeys({ status: 422, code: 'validation-failed', errors: { provider: ['x'] } })[0]).toBe('ops.errors.unknown-provider')
    expect(opsErrorKeys({ status: 422, code: 'validation-failed', errors: { 'items.0.quantity': ['x'] } })[0]).toBe('ops.errors.items-invalid')
    expect(opsErrorKeys({ status: 422, code: 'validation-failed', errors: { 'review.link': ['x'] } })[0]).toBe('ops.errors.review-link')
    expect(opsErrorKeys({ status: 422, code: 'validation-failed', errors: { 'updates.delivered.template_name': ['x'] } })[0]).toBe('ops.errors.template-name')
    // codes other screens already explain keep their words; unknown ones fall through to problemMessageKey
    expect(opsErrorKeys({ status: 409, code: 'window-closed' })).toEqual(['orders.errors.window-closed', 'inbox.errors.window-closed'])
    expect(opsErrorKeys({ status: 500, code: 'server-error' }).some((k) => at(en as Tree, k))).toBe(false)
  })
})

describe('idempotency keys', () => {
  it('keeps the key only while the first attempt may still be running', () => {
    expect(keepsKey({ status: 0, code: 'network' })).toBe(true)
    expect(keepsKey({ status: 429, code: 'rate-limited' })).toBe(true)
    expect(keepsKey({ status: 503, code: 'unavailable' })).toBe(true)
    expect(keepsKey({ status: 409, code: 'idempotency-in-progress' })).toBe(true)
    expect(keepsKey({ status: 409, code: 'order-not-ready' })).toBe(false)
    expect(keepsKey({ status: 422, code: 'validation-failed' })).toBe(false)
    expect(keepsKey({ status: 500, code: 'server-error' })).toBe(false)
  })

  it('reuses the key for a retry of the same payload and changes it with the payload', () => {
    let n = 0
    const keys = attemptKeys(() => `k${++n}`)
    expect(keys.keyFor({ provider: 'fake' })).toBe('k1')
    expect(keys.keyFor({ provider: 'fake' })).toBe('k1')
    keys.failed({ status: 0, code: 'network' })
    expect(keys.keyFor({ provider: 'fake' })).toBe('k1')
    expect(keys.keyFor({ provider: 'other' })).toBe('k2')
    keys.failed({ status: 409, code: 'order-not-ready' })
    expect(keys.keyFor({ provider: 'other' })).toBe('k3')
    keys.done()
    expect(keys.keyFor({ provider: 'other' })).toBe('k4')
    keys.failed(null)
    expect(keys.keyFor({ provider: 'other' })).toBe('k5')
  })
})

describe('items', () => {
  it('shows minor units as an amount and reads them back', () => {
    expect(minorToText(125050)).toBe('1250.50')
    expect(minorToText(125000)).toBe('1250')
    expect(minorToText(5)).toBe('0.05')
    expect(minorToText(null)).toBe('')
    const rows = draftItems([{ title: 'Dress', variant: null, quantity: 2, unit_price: { amount: 45000 } }, { title: 'Shirt', variant: 'L', quantity: 1, unit_price: 12550 }])
    expect(rows).toEqual([{ title: 'Dress', variant: '', quantity: '2', price: '450' }, { title: 'Shirt', variant: 'L', quantity: '1', price: '125.50' }])
    expect(itemsBody(rows)).toEqual([{ title: 'Dress', variant: null, quantity: 2, unit_price: 45000 }, { title: 'Shirt', variant: 'L', quantity: 1, unit_price: 12550 }])
  })

  it('validates items without asking for a phone', () => {
    expect(validateItems([{ title: 'A', variant: '', quantity: '1', price: '10' }])).toEqual({})
    expect(validateItems([{ title: '', variant: '', quantity: '0', price: 'x' }], 'abc', '5')).toEqual({ 'item.0.title': 'required', 'item.0.quantity': 'quantity', 'item.0.price': 'money', shipping: 'money' })
  })
})

describe('change requests', () => {
  it('has copy for every kind and status', () => {
    for (const k of CHANGE_KINDS) both(`ops.change.kind.${k}`)
    for (const s of [...CHANGE_STATUSES, 'other']) both(`ops.change.status.${s}`)
  })

  it('knows which requests are open and which need a person', () => {
    expect(isOpenChange({ status: 'collecting' })).toBe(true)
    expect(isOpenChange({ status: 'pending' })).toBe(true)
    expect(isOpenChange({ status: 'approved' })).toBe(false)
    expect(isOpenChange(null)).toBe(false)
    expect(needsDecision({ status: 'pending' })).toBe(true)
    expect(needsDecision({ status: 'collecting' })).toBe(false)
    expect(changeTone('pending')).toBe('warning')
    expect(changeTone('rejected')).toBe('danger')
    expect(changeTone('whatever')).toBe('neutral')
  })

  it('starts the editor from the proposal, else from the order', () => {
    const order = [{ title: 'Dress', quantity: 1, unit_price: { amount: 45000 } }]
    expect(changeDraft({ proposed: { items: [{ title: 'Dress', variant: 'M', quantity: 2, unit_price: 45000 }] } }, order)).toEqual({ items: [{ title: 'Dress', variant: 'M', quantity: '2', price: '450' }], fromProposal: true })
    expect(changeDraft({ proposed: null }, order)).toEqual({ items: [{ title: 'Dress', variant: '', quantity: '1', price: '450' }], fromProposal: false })
    expect(changeDraft(null, []).items).toHaveLength(1)
    expect(itemsOf({ items: 'nope' })).toBeNull()
    expect(itemsOf({ items: [{ nothing: 1 }] })).toBeNull()
  })

  it('sends items only when they were edited or the request has no proposal', () => {
    const items = [{ title: 'Dress', variant: '', quantity: '2', price: '450' }]
    const base = { items, shipping: '', discount: '', notify: true }
    expect(approveBody({ ...base, touched: false, fromProposal: true, kind: 'items' })).toEqual({ notify: true })
    expect(approveBody({ ...base, touched: true, fromProposal: true, kind: 'items' })).toEqual({ notify: true, items: [{ title: 'Dress', variant: null, quantity: 2, unit_price: 45000 }] })
    expect(approveBody({ ...base, touched: false, fromProposal: false, kind: 'items' }).items).toHaveLength(1)
    expect(approveBody({ ...base, touched: false, fromProposal: false, kind: 'other', notify: false })).toEqual({ notify: false })
    expect(approveBody({ ...base, touched: false, fromProposal: true, kind: 'items', shipping: '60', discount: '0' })).toEqual({ notify: true, shipping: 6000, discount: 0 })
  })
})

describe('delivery', () => {
  it('has copy for every status, message kind, message status, reason and rating', () => {
    for (const s of DELIVERY_STATUSES) { both(`ops.delivery.${s}`); both(`shipping.updates.when.${s}`); both(`board.event.delivery.${s}`) }
    for (const k of [...MESSAGE_KINDS, 'other']) both(`ops.shipment.kind.${k}`)
    for (const s of [...MESSAGE_STATUSES, 'other']) both(`ops.shipment.messageStatus.${s}`)
    for (const r of [...MESSAGE_REASONS, 'other']) both(`ops.shipment.reason.${r}`)
    for (const r of RATINGS) both(`ops.shipment.rating.${r}`)
    for (const s of ['done', 'current', 'upcoming', 'problem']) both(`ops.shipment.stepState.${s}`)
  })

  it('never uses the confirmed (ink and lime) tone for a delivery chip', () => {
    expect(DELIVERY_STATUSES.map(deliveryTone)).toEqual(['info', 'info', 'info', 'warning', 'success', 'danger'])
  })

  it('builds the steps of the timeline', () => {
    const states = (status: string | null, events: { status?: string | null; occurred_at?: string }[] = []) => deliverySteps(status, events).map((s) => `${s.id}:${s.state}`)
    expect(states(null)).toEqual(['picked_up:upcoming', 'in_transit:upcoming', 'out_for_delivery:upcoming', 'delivered:upcoming'])
    expect(states('in_transit')).toEqual(['picked_up:done', 'in_transit:current', 'out_for_delivery:upcoming', 'delivered:upcoming'])
    expect(states('delivered')).toEqual(['picked_up:done', 'in_transit:done', 'out_for_delivery:done', 'delivered:done'])
    expect(states('failed_attempt')).toEqual(['picked_up:done', 'in_transit:done', 'out_for_delivery:done', 'failed_attempt:problem', 'delivered:upcoming'])
    expect(states('returned')).toEqual(['picked_up:done', 'in_transit:done', 'out_for_delivery:done', 'returned:problem'])
    // a failed attempt that was followed by a delivery stays in the story
    expect(states('delivered', [{ status: 'failed_attempt', occurred_at: '2026-12-10T10:00:00Z' }])).toEqual(['picked_up:done', 'in_transit:done', 'out_for_delivery:done', 'failed_attempt:done', 'delivered:done'])
    // the first time the courier reported a step; a status that means nothing (null) is ignored
    const steps = deliverySteps('in_transit', [{ status: 'in_transit', occurred_at: '2026-12-10T12:00:00Z' }, { status: 'in_transit', occurred_at: '2026-12-10T09:00:00Z' }, { status: null, occurred_at: '2026-12-10T08:00:00Z' }])
    expect(steps[1]?.at).toBe('2026-12-10T09:00:00Z')
    expect(steps[0]?.at).toBeNull()
  })

  it('only links http(s) tracking pages', () => {
    expect(safeUrl('https://track.example.test/x?n=1')).toBe('https://track.example.test/x?n=1')
    expect(safeUrl('javascript:alert(1)')).toBeNull()
    expect(safeUrl('data:text/html,x')).toBeNull()
    expect(safeUrl('not a url')).toBeNull()
    expect(safeUrl(null)).toBeNull()
  })

  it('describes a delivery message without ever showing a raw code', () => {
    expect(deliveryMessageView({ kind: 'delivered', status: 'sent', updated_at: 'T1' })).toEqual({ kindKey: 'ops.shipment.kind.delivered', statusKey: 'ops.shipment.messageStatus.sent', tone: 'success', reasonKey: null, at: 'T1', rating: null })
    expect(deliveryMessageView({ kind: 'out_for_delivery', status: 'skipped', reason: 'window_closed' }).reasonKey).toBe('ops.shipment.reason.window_closed')
    expect(deliveryMessageView({ kind: 'out_for_delivery', status: 'failed', reason: 'brand_new_reason' })).toMatchObject({ reasonKey: 'ops.shipment.reason.other', tone: 'danger' })
    expect(deliveryMessageView({ kind: 'review', status: 'scheduled', due_at: 'T2', created_at: 'T0' })).toMatchObject({ tone: 'info', at: 'T2' })
    expect(deliveryMessageView({ kind: 'review', status: 'answered', rating: 'bad', answered_at: 'T3' })).toMatchObject({ rating: 'bad', at: 'T3', reasonKey: null })
    expect(deliveryMessageView({ kind: 'new_kind', status: 'new_status', rating: 'meh' })).toMatchObject({ kindKey: 'ops.shipment.kind.other', statusKey: 'ops.shipment.messageStatus.other', rating: null })
  })
})

describe('the next step on an order (#105)', () => {
  it('puts a pending change first, then the API next action, then booking', () => {
    expect(nextStep({ status: 'confirming', next_action: 'confirm', change_request: { status: 'pending' } })).toBe('review_change')
    expect(nextStep({ status: 'confirming', next_action: 'confirm', change_request: { status: 'collecting' } })).toBe('confirm')
    expect(nextStep({ status: 'new', next_action: 'fix_address' })).toBe('fix_address')
    expect(nextStep({ status: 'awaiting_deposit', next_action: 'resend_deposit_link' })).toBe('resend_deposit_link')
    expect(nextStep({ status: 'confirmed', next_action: null })).toBe('book_shipment')
    expect(nextStep({ status: 'confirmed', next_action: null, delivery: { tracking_number: 'T1' } })).toBeNull()
    expect(nextStep({ status: 'delivered', next_action: null })).toBeNull()
    expect(nextStep(null)).toBeNull()
    for (const s of ['review_change', 'fix_address', 'confirm', 'resend_deposit_link', 'book_shipment']) both(`order.next.${s}`)
  })

  it('offers "resend confirmation" only while the customer is being asked', () => {
    expect(canResendConfirmation({ status: 'confirming', next_action: 'confirm' })).toBe(true)
    expect(canResendConfirmation({ status: 'new', next_action: 'confirm' })).toBe(false)
    expect(canResendConfirmation({ status: 'confirming', next_action: 'fix_address' })).toBe(false)
    expect(readyToShip({ status: 'ready_to_ship' })).toBe(true)
    expect(readyToShip({ status: 'confirming' })).toBe(false)
  })
})

describe('an order from a chat (#112)', () => {
  it('prefills the name, phone and last good address, and says where the address came from', () => {
    const p = draftPrefill({ customer_name: 'Mona', customer_phone: '201012345678', address: { governorate: 'C', area: 'Maadi', street: '9', line: '9, Maadi', confidence: 88, order_number: '#1041' }, address_source: 'previous_order' })
    expect(p).toMatchObject({ name: 'Mona', phone: '201012345678', hasAddress: true, source: 'previous_order', confidence: 88, orderNumber: '#1041' })
    expect(p.address).toMatchObject({ governorate: 'C', area: 'Maadi', street: '9', building: '' })
    expect(draftPrefill({ customer_phone: '2010', address: null, address_source: 'fixed' })).toMatchObject({ name: '', hasAddress: false, source: null, confidence: null })
    expect(draftPrefill(null).phone).toBe('')
  })

  it('puts the orders created from the conversation into the chat timeline', () => {
    const messages = [{ id: 'm2', created_at: '2026-12-10T12:00:00Z' }, { id: 'm1', created_at: '2026-12-10T10:00:00Z' }]
    const orders = [
      { id: 'o1', number: '#1', conversation_id: 'c1', placed_at: '2026-12-10T11:00:00Z' },
      { id: 'o2', number: '#2', conversation_id: null, placed_at: '2026-12-10T11:30:00Z' },
      { id: 'o3', number: '#3', conversation_id: 'c1', placed_at: '2026-12-01T11:00:00Z' },
    ]
    expect(withOrderMarks(messages, orders, 'c1', true).map((e) => e.id)).toEqual(['m2', 'order-o1', 'm1'])
    expect(withOrderMarks(messages, orders, 'c1', false).map((e) => e.id)).toEqual(['m2', 'order-o1', 'm1', 'order-o3'])
    expect(withOrderMarks(messages, null, 'c1', false)).toEqual(messages)
    expect(isOrderMark(withOrderMarks(messages, orders, 'c1', true)[1])).toBe(true)
    expect(isOrderMark(messages[0])).toBe(false)
  })
})

describe('shipping updates settings', () => {
  it('starts from the API defaults', () => {
    const f = courierForm(null)
    expect(DELIVERY_STATUSES.filter((s) => f.updates[s].enabled)).toEqual(['out_for_delivery', 'delivered'])
    expect(f).toMatchObject({ language: 'ar', numberId: '', review: { enabled: false, delayHours: '24', template: '', link: '' } })
  })

  it('validates the delay, the link, the language and template names', () => {
    const f = courierForm({ review: { enabled: true, delay_hours: 24, link: 'https://reviews.example.test/x' }, updates: { delivered: { enabled: true, template_name: 'order_delivered' } } })
    expect(validateCourierForm(f)).toEqual({})
    for (const bad of ['0', '169', '2.5', '', 'abc']) expect(validateCourierForm({ ...f, review: { ...f.review, delayHours: bad } }).delay, bad).toBe('delayRange')
    for (const ok of ['1', '168']) expect(validateCourierForm({ ...f, review: { ...f.review, delayHours: ok } }).delay, ok).toBeUndefined()
    // v-model on <input type=number> gives a number after an edit: it must validate, not throw
    expect(validateCourierForm({ ...f, review: { ...f.review, delayHours: 48 as unknown as string } }).delay).toBeUndefined()
    expect(validateCourierForm({ ...f, review: { ...f.review, delayHours: 200 as unknown as string } }).delay).toBe('delayRange')
    for (const bad of ['http://reviews.example.test', 'reviews.example.test', 'javascript:alert(1)', `https://x.test/${'a'.repeat(500)}`]) expect(validateCourierForm({ ...f, review: { ...f.review, link: bad } }).link, bad).toBe('https')
    expect(validateCourierForm({ ...f, language: 'Arabic' }).language).toBe('language')
    expect(validateCourierForm({ ...f, language: 'en_US' }).language).toBeUndefined()
    expect(validateCourierForm({ ...f, review: { ...f.review, template: 'Bad Name' } })['template.review']).toBe('template')
    for (const k of ['delayRange', 'https', 'language', 'template']) both(`shipping.err.${k}`)
  })

  it('sends null for an empty template, number and link, and never the read-only providers', () => {
    const body = courierBody(courierForm({ providers: ['fake'], number_id: null, review: { enabled: true, delay_hours: 48, template_name: 'review_ar', link: '' }, updates: { picked_up: { enabled: true, template_name: null } } }))
    expect(body).not.toHaveProperty('providers')
    expect(body.number_id).toBeNull()
    expect(body.updates.picked_up).toEqual({ enabled: true, template_name: null })
    expect(body.updates.delivered.enabled).toBe(true)
    expect(body.review).toEqual({ enabled: true, delay_hours: 48, template_name: 'review_ar', link: null })
  })
})

describe('wiring', () => {
  it('recognises the new live events', () => {
    expect(asEvent({ type: 'change_request.updated', id: 'r', order_id: 'o', kind: 'items', status: 'pending' })?.type).toBe('change_request.updated')
    expect(asEvent({ type: 'review.unhappy', order_id: 'o', contact_id: 'c' })?.type).toBe('review.unhappy')
  })

  it('binds N (the same key on an Arabic layout) for "create order"', () => {
    expect(shortcutKey({ code: 'KeyN', key: 'ى' })).toBe('n')
    expect(shortcutKey({ code: 'KeyN', key: 'n', ctrlKey: true })).toBeNull()
    both('shortcuts.inbox.newOrder')
  })

  it('names the new timeline events and the awaiting_change run status', () => {
    for (const type of ['items_changed', 'change_requested', 'change_request_details', 'change_menu_sent', 'change_approved', 'change_rejected', 'change_notice_sent', 'change_notice_skipped', 'shipment_created', 'shipping_update_sent', 'shipping_update_skipped', 'review_requested', 'review_answered', 'review_skipped', 'confirmation_reask']) {
      expect(eventView({ type }).key).toBe(`board.event.${type}`)
      both(`board.event.${type}`)
    }
    expect(eventView({ type: 'delivery_status', data: { status: 'delivered' } }).key).toBe('board.event.delivery.delivered')
    expect(eventView({ type: 'delivery_status', data: { status: 'teleported' } }).key).toBe('board.event.delivery.other')
    both('board.event.delivery.other')
    for (const s of RUN_STATUSES) both(`board.run.statusName.${s}`)
  })
})

describe('resend confirmation keys (one reminder per attempt)', () => {
  it('reuses the key for the same order after a timeout or gateway error, starts a new one after an answer', () => {
    let n = 0
    const of = keyedAttempts(() => `k${++n}`)
    const first = of('o1').keyFor('o1')
    of('o1').failed({ status: 0, code: 'network' })
    expect(of('o1').keyFor('o1')).toBe(first)
    of('o1').failed({ status: 504, code: 'gateway' })
    expect(of('o1').keyFor('o1')).toBe(first)
    expect(of('o2').keyFor('o2')).not.toBe(first)
    of('o1').done()
    expect(of('o1').keyFor('o1')).not.toBe(first)
  })

  it('ends the attempt on a definite refusal', () => {
    let n = 0
    const of = keyedAttempts(() => `k${++n}`)
    const first = of('o1').keyFor('o1')
    of('o1').failed({ status: 409, code: 'order-not-editable' })
    expect(of('o1').keyFor('o1')).not.toBe(first)
  })
})

describe('an order row says each thing once', () => {
  it('the parcel chip shows only what the order\'s own status does not say', () => {
    expect(deliveryAdds('delivered', 'delivered')).toBe(false)
    expect(deliveryAdds('returned', 'returned')).toBe(false)
    expect(deliveryAdds('shipped', 'out_for_delivery')).toBe(true)
    expect(deliveryAdds('shipped', 'failed_attempt')).toBe(true)
    expect(deliveryAdds('shipped', null)).toBe(false)
  })
  it('offers a cancel only while the API takes one', () => {
    expect(['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship'].every((status) => canCancel({ status }))).toBe(true)
    expect(['shipped', 'delivered', 'returned', 'cancelled'].some((status) => canCancel({ status }))).toBe(false)
  })
})
