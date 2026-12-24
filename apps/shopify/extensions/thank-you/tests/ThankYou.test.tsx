/// <reference types="@shopify/ui-extensions/purchase.thank-you.block.render" />
import { waitFor } from '@testing-library/preact'
import { getExtension } from '@shopify/ui-extensions-tester'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ar from '../locales/ar.json'
import en from '../locales/en.default.json'

const extension = getExtension('purchase.thank-you.block.render')
const link = 'https://wa.me/201012345678?text=Please%20confirm'
const answer = (status: number, body: unknown) => (extension.fetch = vi.fn(async () => new Response(JSON.stringify(body), { status })) as never)
const settled = () => new Promise((r) => setTimeout(r, 20))
const empty = () => document.body.querySelector('s-section') === null

beforeEach(() => {
  extension.setUp()
  extension.shopify.i18n.translate = ((key: keyof typeof en) => en[key]) as never
  extension.shopify.orderConfirmation.value = { order: { id: 'gid://shopify/OrderIdentity/1041' }, number: 'QX7R2M', isFirstOrder: true }
  extension.shopify.selectedPaymentOptions.value = [{ type: 'paymentOnDelivery', handle: 'cod' }]
  extension.shopify.extension = { ...extension.shopify.extension, editor: undefined }
  extension.shopify.sessionToken = { get: vi.fn().mockResolvedValue('checkout.token.x') }
  answer(200, { data: { url: link, expires_at: '2026-12-24T14:00:00Z' } })
})
afterEach(() => extension.tearDown())

describe('one last step', () => {
  it('gives a cash on delivery customer the link for this order', async () => {
    await extension.render()
    await waitFor(() => expect(document.body.querySelector('s-button')?.getAttribute('href')).toBe(link))
    const [url, init] = vi.mocked(extension.fetch).mock.calls[0]!
    expect(String(url)).toBe('https://embed.trik.chat/v1/store-pages/shopper/confirm-link?order=1041&language=en&number=QX7R2M')
    expect(new Headers(init?.headers).get('Authorization')).toBe('Bearer checkout.token.x')
    expect(document.body.querySelector('s-section')?.getAttribute('heading')).toBe('One last step')
    expect(document.body.textContent).toContain(en.change)
  })

  it('asks in Arabic for an Arabic checkout', async () => {
    extension.shopify.i18n.translate = ((key: keyof typeof ar) => ar[key]) as never
    await extension.render()
    await waitFor(() => expect(document.body.textContent).toContain(ar.button))
    expect(String(vi.mocked(extension.fetch).mock.calls[0]![0])).toContain('language=ar')
    expect(Object.keys(ar)).toEqual(Object.keys(en))
  })

  it('shows and asks nothing for an order paid online', async () => {
    extension.shopify.selectedPaymentOptions.value = [{ type: 'creditCard', handle: 'card' }]
    await extension.render()
    await settled()
    expect(empty()).toBe(true)
    expect(extension.fetch).not.toHaveBeenCalled()
  })

  it.each([
    ['refuses', () => answer(401, { code: 'invalid-store-credential' })],
    ['is off for the shop', () => answer(404, { code: 'not-found' })],
    ['has no number', () => answer(409, { code: 'whatsapp-not-connected' })],
    ['is down', () => (extension.fetch = vi.fn().mockRejectedValue(new Error('network')) as never)],
    ['gives an address that is not WhatsApp\'s', () => answer(200, { data: { url: 'https://evil.example/' } })],
  ])('leaves the page as it was when Trik %s', async (_, set) => {
    set()
    await extension.render()
    await settled()
    expect(empty()).toBe(true)
  })

  it('shows an example in the checkout editor, without asking', async () => {
    extension.shopify.extension = { ...extension.shopify.extension, editor: { type: 'checkout' } }
    await extension.render()
    await waitFor(() => expect(document.body.textContent).toContain(en.button))
    expect(document.body.querySelector('s-button')?.hasAttribute('href')).toBe(false)
    expect(extension.fetch).not.toHaveBeenCalled()
  })
})
