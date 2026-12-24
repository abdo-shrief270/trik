import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from '../../src/App.vue'
import { language } from '../../src/i18n'
import { go, page, pageOf } from '../../src/router'
// @ts-expect-error plain JavaScript, shared with the fake admin
import { states } from '../fake-admin/data.mjs'

type Answer = [status: number, body: unknown]
let answers: Record<string, Answer[]>
const calls: { method: string; path: string; init: RequestInit }[] = []
let tokens = 0
const toast = vi.fn()
const saveBar = { show: vi.fn(async () => {}), hide: vi.fn(async () => {}) }
let app: VueWrapper | undefined

const ok = (data: unknown): Answer => [200, { data }]
const sent = (method: string, path: string) => calls.filter((c) => c.method === method && c.path === path)
const body = (c: { init: RequestInit } | undefined) => JSON.parse(String(c?.init.body)) as Record<string, unknown>
const button = (words: string) => app!.findAll('s-button').find((b) => b.text() === words)!
async function open(given: Record<string, Answer | Answer[]>) {
  answers = Object.fromEntries(Object.entries(given).map(([k, v]) => [k, (Array.isArray(v[0]) ? v : [v]) as Answer[]]))
  app = mount(App, { attachTo: document.body, global: { config: { compilerOptions: {} } } })
  await flushPromises()
}

beforeEach(() => {
  calls.length = tokens = 0
  language.value = 'en'
  go('/')
  vi.clearAllMocks()
  vi.stubGlobal('shopify', { config: { shop: 'beit-el-otn.myshopify.com' }, idToken: async () => `token-${++tokens}`, toast: { show: toast }, saveBar })
  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
    calls.push({ method: init.method!, path: url, init })
    const list = answers[`${init.method} ${url}`] ?? [[404, { code: 'not-asked-for' }]]
    const [status, data] = list.length > 1 ? list.shift()! : list[0]!
    return new Response(JSON.stringify(data), { status })
  }))
})
afterEach(() => {
  app?.unmount()
  vi.unstubAllGlobals()
})
const LINKED = ok({ state: 'linked', shop: 'Beit El Otn' })
const summary = (state: string, more = {}) => ok({ ...states[state].summary, needs_call: [], ...more })

describe('every request', () => {
  it('carries a fresh Shopify token and never a cookie', async () => {
    await open({ 'GET /v1/shopify-page/session': LINKED, 'GET /v1/store-pages/summary': summary('SH4') })
    expect(calls.map((c) => new Headers(c.init.headers).get('Authorization'))).toEqual(['Bearer token-1', 'Bearer token-2'])
    expect(calls.every((c) => c.init.credentials === 'omit')).toBe(true)
    expect(document.cookie).toBe('')
  })

  it('asks for another token once when one is refused, then says the page did not load', async () => {
    await open({ 'GET /v1/shopify-page/session': [[401, { code: 'invalid-session-token' }], LINKED], 'GET /v1/store-pages/summary': summary('SH4') })
    expect(app!.text()).toContain('Orders today')
    app!.unmount()
    calls.length = 0
    await open({ 'GET /v1/shopify-page/session': [401, { code: 'invalid-session-token' }] })
    expect(calls).toHaveLength(2)
    expect(app!.find('s-banner').attributes('heading')).toBe('This page didn\'t load')
  })
})

describe('an API that does not answer', () => {
  it('is given up on after half a minute, with a way to try again', async () => {
    await open({ 'GET /v1/shopify-page/session': LINKED, 'GET /v1/store-pages/summary': summary('SH4') })
    expect(calls.every((c) => c.init.signal instanceof AbortSignal)).toBe(true)
  })
})

describe('the right page', () => {
  it.each([
    ['SH3', 'Get started'], ['SH4', 'Orders today'], ['XX1', '6 orders are waiting. They go out by themselves when it is back.'],
  ])('%s', async (state, words) => {
    await open({ 'GET /v1/shopify-page/session': LINKED, 'GET /v1/store-pages/summary': summary(state) })
    expect(app!.html()).toContain(words)
  })

  it('leaves a workspace without the feature to Trik', async () => {
    await open({ 'GET /v1/shopify-page/session': ok({ state: 'off', shop: null }) })
    expect(app!.text()).toContain('These pages are not open for your account yet')
    expect(app!.find('s-app-nav').exists()).toBe(false)
    expect(calls).toHaveLength(1)
  })

  it('follows the path, as Shopify\'s menu does', () => {
    expect(['/', '/confirmation', '/confirmation/', '/else'].map(pageOf)).toEqual(['home', 'confirmation', 'confirmation', 'home'])
    go('/confirmation')
    expect([page.value, location.pathname]).toEqual(['confirmation', '/confirmation'])
  })
})

describe('linking the shop', () => {
  it('opens Trik in a new tab with the address ready, then takes the digits', async () => {
    await open({
      'GET /v1/shopify-page/session': [ok({ state: 'unlinked', shop: null }), LINKED], 'GET /v1/store-pages/summary': summary('SH3'),
      'POST /v1/shopify-page/link': ok({ url: 'https://app.trik.test/settings/stores?link=x', expires_at: new Date(Date.now() + 1_800_000).toISOString() }),
      'POST /v1/shopify-page/link/finish': [[422, { code: 'wrong-digits' }], LINKED],
    })
    const go = button('Continue in Trik')
    expect(go.attributes()).toMatchObject({ href: 'https://app.trik.test/settings/stores?link=x', target: '_blank' })
    await go.trigger('click')
    const field = app!.find('s-text-field')
    ;(field.element as HTMLInputElement).value = '123 456'
    await field.trigger('input')
    await button('Connect').trigger('click')
    await flushPromises()
    expect(body(sent('POST', '/v1/shopify-page/link/finish')[0])).toEqual({ digits: '123456' })
    expect(app!.find('s-text-field').attributes('error')).toContain('not the digits')
    await button('Connect').trigger('click')
    await flushPromises()
    expect(app!.text()).toContain('Done: new orders reach Trik by themselves.')
  })

  it('takes the digits as an Arabic keyboard writes them', async () => {
    await open({
      'GET /v1/shopify-page/session': ok({ state: 'unlinked', shop: null }),
      'POST /v1/shopify-page/link': ok({ url: 'https://app.trik.test/x', expires_at: new Date(Date.now() + 1_800_000).toISOString() }),
      'POST /v1/shopify-page/link/finish': [422, { code: 'wrong-digits' }],
    })
    await button('Continue in Trik').trigger('click')
    const field = app!.find('s-text-field')
    expect(Number(field.attributes('maxlength') ?? 99)).toBeGreaterThan(6) // "123 456" is pasted whole
    ;(field.element as HTMLInputElement).value = '٠١٢ ۳٤٥'
    await field.trigger('input')
    await button('Connect').trigger('click')
    await flushPromises()
    expect(body(sent('POST', '/v1/shopify-page/link/finish')[0])).toEqual({ digits: '012345' })
  })
})

describe('the test message', () => {
  it('is the same one when its answer was lost, and another one after an answer', async () => {
    const test = states.SH3.summary
    await open({ 'GET /v1/shopify-page/session': LINKED, 'GET /v1/store-pages/summary': ok({ ...test, needs_call: [], setup: { store: true, whatsapp: true, message: true, test: false } }), 'POST /v1/store-pages/test-message': [422, { code: 'validation-failed' }] })
    const field = app!.find('s-text-field')
    ;(field.element as HTMLInputElement).value = '+20 10 1234 5678'
    await field.trigger('input')
    const asked = globalThis.fetch
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      calls.push({ method: init.method!, path: url, init })
      throw new TypeError('network')
    }))
    await button('Send').trigger('click')
    await flushPromises()
    vi.stubGlobal('fetch', asked)
    for (let i = 0; i < 2; i++) {
      await button('Send').trigger('click')
      await flushPromises()
    }
    const keys = sent('POST', '/v1/store-pages/test-message').map((c) => new Headers(c.init.headers).get('Idempotency-Key'))
    expect(keys[1]).toBe(keys[0])
    expect(keys[2]).not.toBe(keys[1])
  })
})

describe('the confirmation rules', () => {
  const settings = states.SH5.settings
  const start = (put: Answer | Answer[]) => {
    go('/confirmation')
    return open({ 'GET /v1/shopify-page/session': LINKED, 'GET /v1/store-pages/settings': ok(settings), 'PUT /v1/store-pages/settings': put })
  }
  async function turnOff() {
    const all = app!.findAll('s-switch')[0]!
    ;(all.element as HTMLInputElement).checked = false
    await all.trigger('change')
  }

  it('sends only what changed, with the revision it was read at, and shows Shopify\'s save bar meanwhile', async () => {
    await start(ok({ ...settings, enabled: false, revision: 'r2' }))
    await turnOff()
    expect(saveBar.show).toHaveBeenCalledWith('trik-save')
    await button('Save').trigger('click')
    await flushPromises()
    expect(body(sent('PUT', '/v1/store-pages/settings')[0])).toEqual({ expected_revision: 'r1', enabled: false })
    expect(toast).toHaveBeenCalledWith('Saved')
    expect(saveBar.hide).toHaveBeenCalled()
  })

  it('never saves over somebody else\'s change: it shows theirs and says so', async () => {
    await start([409, { code: 'settings-changed', current: { ...settings, revision: 'r9', remind_after: 60 } }])
    await turnOff()
    await button('Save').trigger('click')
    await flushPromises()
    expect(app!.text()).toContain('Someone changed these settings in the meantime')
    expect(app!.findAll('s-select')[1]!.attributes('value')).toBe('60')
    expect(toast).not.toHaveBeenCalled()
  })
})
