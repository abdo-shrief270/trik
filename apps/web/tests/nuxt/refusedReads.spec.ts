import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { clearNuxtData } from '#imports'
import { computed, defineComponent, h, ref } from 'vue'
import { useApi } from '../../app/composables/useApi'
import { useSetup } from '../../app/composables/useSetup'
import { useSessionStore } from '../../app/stores/session'

// the client keeps the fetch it was made with: a fresh one, made with this file's
const net = vi.hoisted(() => ({ asked: [] as string[], setup: [] as object[] }))
vi.mock('openapi-fetch', async (original) => {
  const lib = await original<typeof import('openapi-fetch')>()
  return { ...lib, default: (o: object) => lib.default({ ...o, fetch: async (r: Request) => { net.asked.push(`${r.method} ${new URL(r.url).pathname.replace(/^.*\/v1/, '')}`); return Response.json({ data: net.setup, counts: {}, token: 't' }) } }) }
})

// What the API would only refuse is not asked for: an email that is not confirmed yet, and what a role may not read.
const allowed = ref<string[] | null>(null)
mockNuxtImport('usePermissions', () => () => ({ can: (p: string) => !!allowed.value?.includes(p), loaded: computed(() => !!allowed.value), settled: computed(() => !!allowed.value) }))
mockNuxtImport('useWorkspaceSettings', () => () => ({ settings: ref(null) }))

describe('reads the API would refuse', () => {
  const { asked } = net
  const person = (email_verified: boolean) => { useSessionStore().$patch({ workspaceId: 'w1', user: { id: 'u1', name: 'Mona', email: 'm@example.test', email_verified, two_factor: false } as never }) }
  beforeEach(() => {
    asked.length = 0
    allowed.value = null
    clearNuxtData()
  })
  afterEach(() => { leave(); useSessionStore().$patch({ user: null }) })
  let leave = () => {}
  async function setup() {
    let out!: ReturnType<typeof useSetup>
    const w = await mountSuspended(defineComponent({ setup() { out = useSetup(); return () => h('div') } }))
    leave = () => w.unmount()
    return out
  }
  const answer = (state: string) => ['whatsapp', 'store', 'confirmation'].map((id) => ({ id, optional: false, state }))
  const states = (steps: { id: string; state: string }[]) => Object.fromEntries(steps.map((s) => [s.id, s.state]))

  it('asks for the setup steps once, and says why a person whose email is not confirmed can\'t do them', async () => {
    person(false)
    net.setup = answer('needs_email')
    const { steps, status } = await setup()
    await vi.waitFor(() => expect(status.value).toBe('success'))
    expect(asked).toEqual(['GET /workspace/setup']) // it needs no confirmed email, and nothing else is asked for
    expect(states(steps.value)).toEqual({ whatsapp: 'needsEmail', store: 'needsEmail', confirmation: 'needsEmail' })
    // the live connection is not asked for either; what somebody presses is, and the API answers
    await useApi().POST('/realtime/token', { params: { header: { 'X-Workspace-Id': 'w1' } } })
    expect(asked).toHaveLength(1)
    // confirming the email asks again
    net.setup = answer('todo')
    person(true)
    await vi.waitFor(() => expect(states(steps.value)).toEqual({ whatsapp: 'todo', store: 'todo', confirmation: 'todo' }))
    expect(asked.filter((a) => a === 'GET /workspace/setup')).toHaveLength(2)
    await useApi().GET('/commerce/stores', { params: { header: { 'X-Workspace-Id': 'w1' } } })
    expect(asked).toContain('GET /commerce/stores')
  })

  it('leaves what the role may not see to the API, which says so step by step', async () => {
    person(true)
    net.setup = [...answer('done').slice(1), { id: 'whatsapp', optional: false, state: 'no_access' }]
    const { steps, status } = await setup()
    await vi.waitFor(() => expect(status.value).toBe('success'))
    expect(asked).toEqual(['GET /workspace/setup'])
    expect(states(steps.value)).toEqual({ store: 'done', confirmation: 'done', whatsapp: 'noAccess' })
  })

  it('asks who is signed in when the person comes back from their email, without waiting for the next minute', async () => {
    person(false)
    document.dispatchEvent(new Event('visibilitychange'))
    await vi.waitFor(() => expect(asked).toContain('GET /auth/me'))
    asked.length = 0
    person(true)
    document.dispatchEvent(new Event('visibilitychange'))
    await new Promise((r) => setTimeout(r, 20))
    expect(asked).not.toContain('GET /auth/me')
  })
})
