import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import { clearNuxtData, refreshNuxtData } from '#imports'
import { defineComponent, h } from 'vue'
import { connectRealtime } from '../../app/composables/useRealtime'
import { useFeatures } from '../../app/composables/useFeatures'
import { useSessionStore } from '../../app/stores/session'
import { openLive } from '../../layers/ui/composables/useLiveConnection'

// Screens read again by themselves now, so they also meet an API that doesn't answer (a lost network, a release) by themselves:
// what is on the screen stays.
type Answer = { status?: number; body: object }
const net = vi.hoisted(() => ({ asked: [] as string[], answers: {} as Record<string, Answer> }))
vi.mock('openapi-fetch', async (original) => {
  const lib = await original<typeof import('openapi-fetch')>()
  return { ...lib, default: (o: object) => lib.default({ ...o, fetch: async (r: Request) => {
    const path = `${r.method} ${new URL(r.url).pathname.replace(/^.*\/v1/, '')}`
    net.asked.push(path)
    const a = net.answers[path]
    return Response.json(a?.body ?? { data: [] }, { status: a?.status ?? 200 })
  } }) }
})
const lib = vi.hoisted(() => ({ made: [] as { options: { getToken: () => Promise<string> } }[], Unauthorized: class extends Error {} }))
vi.mock('centrifuge', () => ({
  UnauthorizedError: lib.Unauthorized,
  Centrifuge: class { constructor(public url: string, public options: { getToken: () => Promise<string> }) { lib.made.push(this) } on() {} connect() {} disconnect() {} },
}))

let leave = () => {}
beforeEach(() => {
  net.asked = []
  net.answers = {}
  sessionStorage.clear()
  document.cookie = 'XSRF-TOKEN=x'
  clearNuxtData()
  useSessionStore().$patch({ workspaceId: 'w1', user: { id: 'u1', name: 'Mona', email: 'm@example.test', email_verified: true, two_factor: false } as never })
})
afterEach(async () => { leave(); await openLive(null); vi.useRealTimers(); useSessionStore().$patch({ user: null }) })
async function use<T>(composable: () => T): Promise<T> {
  let out!: T
  const w = await mountSuspended(defineComponent({ setup() { out = composable(); return () => h('div') } }))
  leave = () => w.unmount()
  return out
}

describe('an API that does not answer a read nobody asked for', () => {
  it('leaves the features and their marks as they were', async () => {
    net.answers['GET /workspace/features'] = { body: { data: { features: { campaigns: false }, items: [{ key: 'campaigns', view: 'locked', plan: { name: 'Pro' } }] } } }
    const { view, detail } = await use(useFeatures)
    await vi.waitFor(() => expect(view('campaigns')).toBe('locked'))
    const before = [view('campaigns'), detail('campaigns')]
    vi.useFakeTimers()
    net.answers['GET /workspace/features'] = { status: 502, body: {} }
    void refreshNuxtData('features:w1')
    await vi.advanceTimersByTimeAsync(20_000)
    expect(net.asked.filter((a) => a === 'GET /workspace/features').length).toBeGreaterThan(1)
    expect([view('campaigns'), detail('campaigns')]).toEqual(before)
  })

  it('asks for live updates again soon after a release, and stops only where they are refused', async () => {
    await openLive(null)
    await connectRealtime('u2', 'w1')
    const token = () => lib.made.at(-1)!.options.getToken().then(() => 'ok', (e: unknown) => (e instanceof lib.Unauthorized ? 'refused' : 'again'))
    const answers: [Answer, string][] = [
      [{ status: 503, body: {} }, 'again'], [{ status: 502, body: {} }, 'again'], [{ status: 503, body: { code: 'realtime-unavailable', title: 'x', status: 503 } }, 'refused'],
      [{ status: 401, body: {} }, 'refused'], [{ status: 403, body: {} }, 'refused'], [{ status: 423, body: { code: 'workspace-suspended', status: 423 } }, 'refused'],
    ]
    for (const [answer, expected] of answers) {
      net.answers['POST /realtime/token'] = answer
      net.asked = []
      expect(await token(), JSON.stringify(answer)).toBe(expected)
      expect(net.asked).toEqual(['POST /realtime/token'])
    }
  })
})
