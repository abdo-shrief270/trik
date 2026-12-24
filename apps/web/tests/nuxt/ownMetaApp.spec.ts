import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import WaOwnApp from '../../layers/settings/components/WaOwnApp.vue'
import { useSessionStore } from '../../app/stores/session'

/** The dialog of a seller's own Meta app: what it sends, what it says, and that it forgets the verify token. */
const net = vi.hoisted(() => ({ sent: [] as { what: string; body: unknown }[], refuse: null as null | { code: string; missing?: string[] }, live: [] as ((e: { type: string }) => void)[] }))
vi.mock('openapi-fetch', async (original) => {
  const lib = await original<typeof import('openapi-fetch')>()
  const reply = async (r: Request) => {
    const path = new URL(r.url).pathname.replace(/^.*\/v1/, '')
    if (r.method === 'GET' || !path.startsWith('/whatsapp')) return Response.json({ data: [] })
    net.sent.push({ what: `${r.method} ${path}`, body: await r.clone().json().catch(() => null) })
    if (net.refuse) return Response.json({ status: 422, title: 'x', ...net.refuse }, { status: 422, headers: { 'content-type': 'application/problem+json' } })
    return Response.json({ data: { ...number('waiting'), verify_token: 'SHOWN-ONCE' } })
  }
  return { ...lib, default: (o: object) => lib.default({ ...o, fetch: async (r: Request) => reply(r) }) }
})
mockNuxtImport('onRealtime', () => (h: (e: { type: string }) => void) => { net.live.push(h) })

const number = (state: 'waiting' | 'receiving' | null) => ({ id: 'n1', status: 'active', provider: 'meta_cloud', display_phone_number: '+20 100 000 0001', needs_own_app: state === null,
  own_app: state && { app_id: '4440001', callback_url: 'https://api.example.test/webhooks/whatsapp/meta_app/1', state, callback: 'manual' as const, callback_error: 'app' as const } })
const values: Record<string, string> = { app_id: '4440001', app_secret: 'a1b2c3d4e5f60718293a4b5c6d7e8f90', external_id: '5550001', waba_id: '7770001', access_token: 'EAABsellerSystemUserToken' }

async function mount(target: string, numbers: unknown[]) {
  const w = await mountSuspended(WaOwnApp, { props: { modelValue: target, numbers: numbers as never, 'onUpdate:modelValue': (v: string | null) => w.setProps({ modelValue: v }) } })
  const fill = async (only = Object.keys(values)) => {
    const inputs = w.findAll('form input')
    const names = w.findAll('form [data-field]').map((f) => f.attributes('data-field')!)
    for (const [i, name] of names.entries()) if (only.includes(name)) await inputs[i]!.setValue(values[name])
  }
  return { w, fill, submit: () => w.find('form').trigger('submit') }
}

beforeEach(() => {
  net.sent.length = net.live.length = 0
  net.refuse = null
  document.cookie = 'XSRF-TOKEN=t'
  useSessionStore().$patch({ workspaceId: 'w1', user: { id: 'u1', name: 'Mona', email: 'm@example.test', email_verified: true } as never })
})

describe('own Meta app dialog', () => {
  it('sends a new number\'s details, then shows the address and the verify token, and forgets the token when closed', async () => {
    const { w, fill, submit } = await mount('new', [])
    await submit()
    expect(net.sent).toEqual([]) // nothing leaves with an empty form
    await fill()
    await submit()
    await vi.waitFor(() => expect(w.text()).toContain('SHOWN-ONCE'))
    expect(net.sent).toEqual([{ what: 'POST /whatsapp/numbers', body: { provider: 'meta_cloud', external_id: '5550001', waba_id: '7770001', credentials: { app_id: '4440001', app_secret: values.app_secret, access_token: values.access_token, pin: null } } }])
    expect(w.text()).toContain('/webhooks/whatsapp/meta_app/1')
    expect(w.html()).not.toContain(values.app_secret)
    expect(w.emitted('refresh')).toBeTruthy()

    await w.setProps({ modelValue: null, numbers: [number('waiting')] as never })
    await w.setProps({ modelValue: 'n1' })
    expect(w.text()).not.toContain('SHOWN-ONCE')
    w.unmount()
  })

  it('adds what is missing with two values, keeping the token Trik has', async () => {
    const { w, fill, submit } = await mount('n1', [number(null)])
    await fill(['app_id', 'app_secret'])
    await submit()
    await vi.waitFor(() => expect(net.sent).toHaveLength(1))
    expect(net.sent[0]).toEqual({ what: 'PUT /whatsapp/numbers/n1/own-app', body: { app_id: '4440001', app_secret: values.app_secret } })
    w.unmount()
  })

  it('says why Meta refused and how to fix it, and asks for the PIN only then', async () => {
    const { w, fill, submit } = await mount('new', [])
    await fill()
    net.refuse = { code: 'own-app-token-permissions', missing: ['whatsapp_business_management'] }
    await submit()
    await vi.waitFor(() => expect(w.find('[data-problem=own-app-token-permissions]').text()).toContain('whatsapp_business_management'))
    expect(w.find('[data-field=pin]').exists()).toBe(false)
    net.refuse = { code: 'own-app-number-not-registered' }
    await submit()
    await vi.waitFor(() => expect(w.find('[data-field=pin]').exists()).toBe(true))
    w.unmount()
  })

  it('asks for the account id when the one typed long ago is wrong, so the form is a way out', async () => {
    const { w, fill, submit } = await mount('n1', [number(null)])
    await fill(['app_id', 'app_secret'])
    expect(w.find('[data-field=waba_id]').exists()).toBe(false)
    net.refuse = { code: 'own-app-number-not-in-account' }
    await submit()
    await vi.waitFor(() => expect(w.find('[data-field=waba_id]').exists()).toBe(true))
    net.refuse = null
    await fill(['waba_id'])
    await submit()
    await vi.waitFor(() => expect(net.sent).toHaveLength(2))
    expect(net.sent[1]!.body).toEqual({ app_id: '4440001', app_secret: values.app_secret, waba_id: '7770001' })
    w.unmount()
  })

  it('turns green when the first message arrives', async () => {
    const { w } = await mount('n1', [number('waiting')])
    expect(w.find('[data-webhook=waiting]').exists()).toBe(true)
    net.live.forEach((h) => h({ type: 'whatsapp.number_receiving' }))
    expect(w.emitted('refresh')).toBeTruthy()
    await w.setProps({ numbers: [number('receiving')] as never })
    await nextTick()
    expect(w.find('[data-webhook=verified]').exists()).toBe(true)
    w.unmount()
  })
})
