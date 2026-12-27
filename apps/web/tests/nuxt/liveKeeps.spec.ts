import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import { clearNuxtData, useAsyncData } from '#imports'
import { defineComponent, h } from 'vue'
import { call, inWorkspace, useApi } from '../../app/composables/useApi'
import { refreshQuietly, useLiveData } from '../../app/composables/useLiveData'
import { usePermissions } from '../../app/composables/usePermissions'
import { useSessionStore } from '../../app/stores/session'
import { openLive } from '../../layers/ui/composables/useLiveConnection'

// Every list on the screen is read again by itself now. A read that is under way, or that gets no answer (a tunnel, a release),
// must not take away what somebody is looking at or typing in.
const net = vi.hoisted(() => ({ asked: [] as string[], answers: {} as Record<string, { status?: number; body: object }>, slow: 0 }))
vi.mock('openapi-fetch', async (original) => {
  const lib = await original<typeof import('openapi-fetch')>()
  return { ...lib, default: (o: object) => lib.default({ ...o, fetch: async (r: Request) => {
    const path = `${r.method} ${new URL(r.url).pathname.replace(/^.*\/v1/, '')}`
    net.asked.push(path)
    const a = net.answers[path]
    if (net.slow) await new Promise((done) => setTimeout(done, net.slow))
    return Response.json(a?.body ?? { data: [] }, { status: a?.status ?? 200 })
  } }) }
})
let hear = (_: object) => {}
class Fake {
  on(event: string, fn: (ctx: object) => void) { if (event === 'publication') hear = (data) => fn({ data }); if (event === 'connected') this.up = () => fn({}) }
  up = () => {}
  connect() { this.up() }
  disconnect() {}
}

let leave = () => {}
beforeEach(async () => {
  Object.assign(net, { asked: [], answers: {}, slow: 0 })
  clearNuxtData()
  useSessionStore().$patch({ workspaceId: 'w1', user: { id: 'u1', name: 'Mona', email: 'm@example.test', email_verified: true, two_factor: false } as never })
  await openLive(null)
  await openLive({ key: 'test', url: 'ws://x', token: async () => 't', refused: () => false, load: async () => ({ Centrifuge: Fake, UnauthorizedError: Error }) })
})
afterEach(async () => { leave(); await openLive(null); vi.useRealTimers(); useSessionStore().$patch({ user: null }) })
async function use<T>(composable: () => T): Promise<T> {
  let out!: T
  const w = await mountSuspended(defineComponent({ setup() { out = composable(); return () => h('div') } }))
  leave = () => w.unmount()
  return out
}
const may = (...permissions: string[]) => { net.answers['GET /workspace/permissions'] = { body: { data: { role: 'agent', permissions } } } }

describe('what a person may do', () => {
  it('counts while it is read again, and through an API that does not answer', async () => {
    may('orders.orders.view')
    const { can, loaded, settled } = await use(usePermissions)
    expect(loaded.value).toBe(false)
    await vi.waitFor(() => expect(loaded.value).toBe(true))

    const seen: boolean[] = []
    vi.useFakeTimers()
    net.slow = 300
    net.answers['GET /workspace/permissions'] = { status: 502, body: {} }
    void refreshQuietly(['permissions:w1']).catch(() => {})
    for (let i = 0; i < 60; i++) { // its own three tries, and the ones after
      await vi.advanceTimersByTimeAsync(500)
      seen.push(loaded.value && settled.value && can('orders.orders.view'))
    }
    expect(seen).not.toContain(false)
    expect(net.asked.length).toBeGreaterThan(4)

    may('contacts.contacts.view') // another role
    await vi.advanceTimersByTimeAsync(60_000)
    expect([can('orders.orders.view'), can('contacts.contacts.view')]).toEqual([false, true])

    net.answers['GET /workspace/permissions'] = { status: 403, body: { code: 'forbidden', status: 403 } } // no longer in this shop
    void refreshQuietly(['permissions:w1']).catch(() => {})
    await vi.advanceTimersByTimeAsync(2_000)
    expect([can('contacts.contacts.view'), loaded.value]).toEqual([false, false])
  })
})

describe('a list that is read again by itself', () => {
  const list = (key: string, swallow: boolean) => useAsyncData(key, async () => {
    try {
      return (await call(useApi().GET('/workspace/members', { params: inWorkspace() }))).data ?? []
    } catch (e) {
      if (swallow) return []
      throw e
    }
  }, { default: () => [] })

  it.each([['that says what went wrong', 'team-members:w1', false], ['that shows nothing instead', 'members:w1', true]])('one %s keeps its rows, and tries again', async (_, key, swallow) => {
    net.answers['GET /workspace/members'] = { body: { data: [{ user_id: 'u1', name: 'Mona' }] } }
    const { data, error, status } = await use(() => { useLiveData(); return list(key, swallow) })
    await vi.waitFor(() => expect(data.value).toHaveLength(1))
    const seen: number[] = []
    vi.useFakeTimers()
    net.answers['GET /workspace/members'] = { status: 502, body: {} }
    net.asked = []
    hear({ type: 'changed', area: 'members' })
    for (let i = 0; i < 40; i++) { await vi.advanceTimersByTimeAsync(100); seen.push(data.value!.length) }
    expect(net.asked).toContain('GET /workspace/members')
    expect(new Set(seen)).toEqual(new Set([1]))
    expect([error.value, status.value]).toEqual([undefined, 'success'])

    net.answers['GET /workspace/members'] = { body: { data: [{ user_id: 'u1' }, { user_id: 'u2' }] } } // nobody says again that it changed
    await vi.advanceTimersByTimeAsync(6_000)
    expect(data.value).toHaveLength(2)

    net.answers['GET /workspace/members'] = { status: 403, body: { code: 'forbidden', status: 403 } } // refused: that is an answer
    hear({ type: 'changed', area: 'members' })
    await vi.advanceTimersByTimeAsync(10_000)
    expect(data.value).toEqual([])
  })
})
