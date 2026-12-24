/// <reference types="@shopify/ui-extensions/admin.order-details.block.render" />
import { fireEvent, waitFor } from '@testing-library/preact'
import { getExtension } from '@shopify/ui-extensions-tester'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ar from '../locales/ar.json'
import en from '../locales/en.default.json'

const extension = getExtension('admin.order-details.block.render')
const both = (e: string, a: string) => ({ en: e, ar: a })
const order = {
  external_id: '1041', found: true, can_send_again: false, chat_url: 'https://app.trik.chat/inbox?c=1',
  confirmation: { state: 'confirmed', tone: 'confirmed', label: both("Trik'd ✓", "Trik'd ✓"), detail: both('Mona confirmed on WhatsApp, 12:32', 'التأكيد من منى على WhatsApp، 12:32') },
  risk: { band: 'low', score: 18, label: both('Low', 'قليل'), detail: both('Accepted 4 of the last 4 orders', 'استلم آخر 4 طلبات كلهم') },
  address: { state: 'clear', score: 96, label: both('Clear', 'واضح') },
}
let answers: [status: number, body: unknown][]
const asked = () => vi.mocked(extension.fetch).mock.calls.map(([url, init]) => [String(url), init] as const)
const text = () => document.body.textContent ?? ''
const button = (words: string) => [...document.body.querySelectorAll('s-button')].find((b) => b.textContent === words)

beforeEach(() => {
  extension.setUp()
  answers = [[200, { data: [order] }]]
  extension.shopify.data = { selected: [{ id: 'gid://shopify/Order/1041' }] }
  extension.shopify.i18n.translate = ((key: keyof typeof en) => en[key]) as never
  extension.shopify.query = vi.fn().mockResolvedValue({ data: { order: { phone: null, shippingAddress: { phone: '+20 10 1234 5678' }, billingAddress: null } } })
  extension.fetch = vi.fn(async () => {
    const [status, body] = answers.length > 1 ? answers.shift()! : answers[0]!
    return new Response(JSON.stringify(body), { status })
  }) as never
})
afterEach(() => extension.tearDown())

describe('the box on an order', () => {
  it('answers "can I ship this?" for this order', async () => {
    await extension.render()
    await waitFor(() => expect(text()).toContain('Mona confirmed on WhatsApp, 12:32'))
    const [url, init] = asked()[0]!
    expect(url).toBe('/v1/store-pages/orders/lookup') // the app's own address: Shopify adds the ID token
    expect(JSON.parse(String(init?.body))).toEqual({ external_ids: ['1041'] })
    expect(new Headers(init?.headers).has('Authorization')).toBe(false)
    expect([...document.body.querySelectorAll('s-badge')].map((b) => [b.getAttribute('tone'), b.textContent])).toEqual([['success', "Trik'd ✓"], ['success', 'Low · 18'], ['success', 'Clear · 96']])
    expect(button('Open chat')?.getAttribute('href')).toBe('https://app.trik.chat/inbox?c=1')
    await waitFor(() => expect(button('Call')?.getAttribute('href')).toBe('tel:+201012345678'))
  })

  it('speaks the admin\'s language', async () => {
    extension.shopify.i18n.translate = ((key: keyof typeof ar) => ar[key]) as never
    await extension.render()
    await waitFor(() => expect(text()).toContain('التأكيد من منى على WhatsApp، 12:32'))
    expect(text()).toContain('قليل · 18')
    expect(Object.keys(ar)).toEqual(Object.keys(en))
  })

  it('sends the confirmation again, once a click, and says what happened', async () => {
    const waiting = { ...order, can_send_again: true, confirmation: { ...order.confirmation, state: 'waiting', tone: 'info', label: both('Waiting for a reply', 'مستني الرد') } }
    answers = [[200, { data: [waiting] }], [202, { data: { result: 'sent' } }], [200, { data: [waiting] }], [429, { code: 'rate-limited' }]]
    await extension.render()
    await waitFor(() => expect(button('Send again')).toBeTruthy())
    fireEvent.click(button('Send again')!)
    await waitFor(() => expect(text()).toContain(en.sent))
    const [url, init] = asked()[1]!
    expect(url).toBe('/v1/store-pages/orders/1041/send-again')
    expect(new Headers(init?.headers).get('Idempotency-Key')).toMatch(/^[0-9a-f-]{36}$/)
    fireEvent.click(button('Send again')!)
    await waitFor(() => expect(text()).toContain(en.tooMany))
  })

  it.each([[401, 'off'], [404, 'off'], [500, 'failed']] as const)('says so when Trik answers %i', async (status, words) => {
    answers = [[status, { code: 'x' }]]
    await extension.render()
    await waitFor(() => expect(text()).toContain(en[words]))
  })

  it('says when Trik does not have the order, and hides "Call" without a phone', async () => {
    answers = [[200, { data: [{ external_id: '1041', found: false }] }]]
    await extension.render()
    await waitFor(() => expect(text()).toContain(en.unknown))

    extension.tearDown()
    extension.setUp()
    extension.shopify.data = { selected: [{ id: 'gid://shopify/Order/1041' }] }
    extension.shopify.i18n.translate = ((key: keyof typeof en) => en[key]) as never
    extension.shopify.query = vi.fn().mockRejectedValue(new Error('not approved for phone'))
    extension.fetch = vi.fn(async () => new Response(JSON.stringify({ data: [{ ...order, risk: null }] }))) as never
    await extension.render()
    await waitFor(() => expect(text()).toContain('Clear · 96'))
    expect(button('Call')).toBeUndefined()
    expect(text()).not.toContain(en.risk)
  })
})
