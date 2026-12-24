import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed } from 'vue'
import en from '../../i18n/locales/en.json'
import WaLegacySettings from '../../layers/settings/components/WaLegacySettings.vue'
import { useSessionStore } from '../../app/stores/session'

/** Settings › WhatsApp where `whatsapp_onboarding` is off (production's default): deleting a template asks first, as in the new page. */
const net = vi.hoisted(() => ({ asked: [] as string[], confirms: [] as { title: string; body?: string; tone?: string }[], answer: false }))
vi.mock('openapi-fetch', async (original) => {
  const lib = await original<typeof import('openapi-fetch')>()
  const reply = (r: Request) => {
    const path = new URL(r.url).pathname.replace(/^.*\/v1/, '')
    net.asked.push(`${r.method} ${path}`)
    if (r.method === 'DELETE') return new Response(null, { status: 204 })
    if (path.endsWith('/templates')) return Response.json({ data: [{ name: 'order_confirmation', language: 'ar', category: 'UTILITY', status: 'APPROVED', components: [] }] })
    if (path === '/whatsapp/numbers') return Response.json({ data: [{ id: 'n1', status: 'active', provider: '360dialog', display_phone_number: '+20 100 000 0000' }] })
    return Response.json({ data: [] })
  }
  return { ...lib, default: (o: object) => lib.default({ ...o, fetch: async (r: Request) => reply(r) }) }
})
mockNuxtImport('usePermissions', () => () => ({ can: () => true, loaded: computed(() => true), settled: computed(() => true) }))
mockNuxtImport('useConfirm', () => () => async (o: { title: string }) => { net.confirms.push(o); return net.answer })

beforeEach(() => {
  net.asked.length = net.confirms.length = 0
  document.cookie = 'XSRF-TOKEN=t' // a write asks for it first otherwise
  useSessionStore().$patch({ workspaceId: 'w1', user: { id: 'u1', name: 'Mona', email: 'm@example.test', email_verified: true } as never })
})

describe('the older WhatsApp page', () => {
  it('asks before it deletes a template, and deletes only after a yes', async () => {
    const w = await mountSuspended(WaLegacySettings)
    const button = () => w.findAll('button').find((b) => b.attributes('aria-label')?.includes('order_confirmation'))
    await vi.waitFor(() => expect(button()).toBeTruthy())
    const deletes = () => net.asked.filter((a) => a.startsWith('DELETE'))

    await button()!.trigger('click')
    await vi.waitFor(() => expect(net.confirms).toHaveLength(1))
    expect(net.confirms[0]).toMatchObject({ tone: 'danger' })
    expect(net.confirms[0]!.title).toContain('order_confirmation')
    expect(deletes()).toEqual([])

    net.answer = true
    await button()!.trigger('click')
    await vi.waitFor(() => expect(deletes()).toEqual(['DELETE /whatsapp/numbers/n1/templates/order_confirmation']))
    w.unmount()
  })
})

describe('assignment history', () => {
  it('has words for every reason the API gives', async () => {
    type Reason = NonNullable<import('../../app/types/api').components['schemas']['AssignmentEvent']['reason']>
    // the type fails to compile when the contract gains a reason that has no words here
    const all: Record<Reason, true> = { new: true, reopened: true, team: true, agent_offline: true, backlog: true, branch: true }
    expect(Object.keys(en.inbox.assignments.reason).sort()).toEqual(Object.keys(all).sort())
  })
})
