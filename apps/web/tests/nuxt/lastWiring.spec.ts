import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { defineComponent, h, reactive, ref } from 'vue'
import { useAutomationEditor } from '../../layers/automations/composables/useAutomationEditor'
import { useCheckoutReturn } from '../../layers/billing/composables/useCheckoutReturn'
import { CHECKOUT_ASKS } from '../../layers/billing/utils/billing'
import { useSessionStore } from '../../app/stores/session'

// Two people on one automation, and coming back from a checkout: what is sent, and what is believed.
const { api, route } = vi.hoisted(() => ({ api: { GET: vi.fn(), POST: vi.fn(), PATCH: vi.fn() }, route: { query: {} as Record<string, string>, path: '/', params: {}, hash: '' } }))
mockNuxtImport('useApi', () => () => api)
mockNuxtImport('useRoute', () => () => reactive(route))
mockNuxtImport('useConfirm', () => () => async () => true)
mockNuxtImport('usePermissions', () => () => ({ can: () => true, loaded: ref(true) }))

const ok = (data: unknown) => ({ data: { data }, response: new Response(null, { status: 200 }) })
const refused = (status: number, code: string, more = {}) => ({ error: { status, code, ...more }, response: new Response(null, { status }) })
async function mount<T>(setup: () => T) {
  let out!: T
  const w = await mountSuspended(defineComponent({ setup() { out = setup(); return () => h('div') } }))
  return { out, unmount: () => w.unmount() }
}
beforeEach(() => {
  useSessionStore().workspaceId = 'w1'
  for (const f of Object.values(api)) f.mockReset()
  route.query = {}
})

describe('two people on one automation', () => {
  const flow = (text: string) => ({ trigger: { type: 'keyword', keywords: ['hi'] }, start: 's1', steps: [{ id: 's1', type: 'send_text', text, next: null }] })
  const automation = (revision: string, text = 'first', more = {}) => ({ id: 'a1', name: 'Welcome', description: null, status: 'draft', trigger: 'keyword', priority: 100, published_version: null, draft_changed: true, recipe_key: null, live_runs: 0, last_error: null, revision, created_at: '2026-12-01T00:00:00Z', updated_at: '2026-12-23T10:00:00Z', definition: flow(text), ...more })
  const changed = (current: object) => refused(409, 'automation-changed', { current })
  const open = async () => {
    api.GET.mockResolvedValue(ok(automation('r1')))
    const m = await mount(() => useAutomationEditor(ref('a1'), () => {}))
    await vi.waitFor(() => expect(m.out.automation.value).not.toBeNull())
    return m
  }
  const type = (ed: ReturnType<typeof useAutomationEditor>, text: string) => ed.setStep(ed.flow.value.steps[0]!.id, { text } as never)
  const bodies = () => api.PATCH.mock.calls.map(([, o]) => (o as { body: { expected_revision?: string; definition?: { steps: { text: string }[] } } }).body)

  it('a save says which revision it was made on, and the next one uses the answer\'s', async () => {
    const { out: ed, unmount } = await open()
    type(ed, 'mine')
    api.PATCH.mockResolvedValueOnce(ok(automation('r2', 'mine')))
    expect(await ed.save()).toBe(true)
    type(ed, 'again')
    api.PATCH.mockResolvedValueOnce(ok(automation('r3', 'again')))
    await ed.save()
    expect(bodies().map((b) => b.expected_revision)).toEqual(['r1', 'r2'])
    unmount()
  })
  it('someone only renamed it: the save goes again without a question', async () => {
    const { out: ed, unmount } = await open()
    type(ed, 'mine')
    api.PATCH.mockResolvedValueOnce(changed(automation('r2', 'first', { name: 'Hello' }))).mockResolvedValueOnce(ok(automation('r3', 'mine', { name: 'Hello' })))
    expect(await ed.save()).toBe(true)
    expect(bodies().map((b) => b.expected_revision)).toEqual(['r1', 'r2'])
    expect(ed.conflict.value).toBeNull()
    expect(ed.automation.value!.name).toBe('Hello')
    unmount()
  })
  it('someone changed the flow: keep mine sends mine over the version that was shown', async () => {
    const { out: ed, unmount } = await open()
    type(ed, 'mine')
    api.PATCH.mockResolvedValueOnce(changed(automation('r2', 'theirs'))).mockResolvedValueOnce(ok(automation('r3', 'mine')))
    const saving = ed.save()
    await vi.waitFor(() => expect(ed.conflict.value?.current.revision).toBe('r2'))
    expect(api.PATCH).toHaveBeenCalledTimes(1)
    ed.decide('mine')
    expect(await saving).toBe(true)
    expect(bodies()[1]).toMatchObject({ expected_revision: 'r2', definition: { steps: [{ text: 'mine' }] } })
    expect(ed.dirty.value).toBe(false)
    unmount()
  })
  it('take theirs shows theirs and sends nothing; closing the question keeps the edits', async () => {
    const { out: ed, unmount } = await open()
    type(ed, 'mine')
    api.PATCH.mockResolvedValue(changed(automation('r2', 'theirs')))
    const first = ed.save()
    await vi.waitFor(() => expect(ed.conflict.value).not.toBeNull())
    ed.decide(null)
    expect(await first).toBe(false)
    expect(ed.dirty.value).toBe(true)
    const second = ed.save()
    await vi.waitFor(() => expect(ed.conflict.value).not.toBeNull())
    ed.decide('theirs')
    expect(await second).toBe(false)
    expect(api.PATCH).toHaveBeenCalledTimes(2)
    expect((ed.flow.value.steps[0] as unknown as { text: string }).text).toBe('theirs')
    expect(ed.dirty.value).toBe(false)
    unmount()
  })
  it('publishing over a draft nobody here has seen shows it instead', async () => {
    const { out: ed, unmount } = await open()
    api.POST.mockResolvedValue(changed(automation('r2', 'theirs')))
    await ed.publish()
    expect(api.POST.mock.calls[0]![1].body).toEqual({ expected_revision: 'r1' })
    expect((ed.flow.value.steps[0] as unknown as { text: string }).text).toBe('theirs')
    expect(api.POST).toHaveBeenCalledTimes(1)
    unmount()
  })
  it('someone saves again while the question is open: it is asked again, about the newest one', async () => {
    const { out: ed, unmount } = await open()
    type(ed, 'mine')
    api.PATCH.mockResolvedValueOnce(changed(automation('r2', 'theirs'))).mockResolvedValueOnce(changed(automation('r3', 'theirs again'))).mockResolvedValueOnce(ok(automation('r4', 'mine')))
    const saving = ed.save()
    for (const r of ['r2', 'r3']) {
      await vi.waitFor(() => expect(ed.conflict.value?.current.revision).toBe(r))
      ed.decide('mine')
    }
    expect(await saving).toBe(true)
    expect(bodies().map((b) => [b.expected_revision, b.definition!.steps[0]!.text])).toEqual([['r1', 'mine'], ['r2', 'mine'], ['r3', 'mine']])
    unmount()
  })
  it('keep mine on publish saves mine first: theirs never goes live in its place', async () => {
    const { out: ed, unmount } = await open()
    // typed while it is being published, and someone else saved in between
    api.POST.mockImplementationOnce(async () => { type(ed, 'mine'); return changed(automation('r2', 'theirs')) })
      .mockResolvedValueOnce(ok(automation('r3', 'mine', { published_version: 1 })))
    api.PATCH.mockResolvedValueOnce(ok(automation('r3', 'mine')))
    const publishing = ed.publish()
    await vi.waitFor(() => expect(ed.conflict.value).not.toBeNull())
    ed.decide('mine')
    await publishing
    expect(bodies()).toMatchObject([{ expected_revision: 'r2', definition: { steps: [{ text: 'mine' }] } }])
    expect(api.POST.mock.calls.map(([, o]) => o.body.expected_revision)).toEqual(['r1', 'r3'])
    expect(ed.dirty.value).toBe(false)
    unmount()
  })
  it('an API that knows no revisions is asked as before', async () => {
    api.GET.mockResolvedValue(ok(automation(undefined as never)))
    const { out: ed, unmount } = await mount(() => useAutomationEditor(ref('a1'), () => {}))
    await vi.waitFor(() => expect(ed.automation.value).not.toBeNull())
    type(ed, 'mine')
    api.PATCH.mockResolvedValueOnce(ok(automation(undefined as never, 'mine')))
    expect(await ed.save()).toBe(true)
    expect(JSON.stringify(bodies()[0])).not.toContain('expected_revision')
    unmount()
  })
})

describe('back from a checkout', () => {
  const id = '0192f000-0000-7000-8000-000000000001'
  const payment = (status: string) => ({ id, status, method: 'checkout', amount: 149900, currency: 'EGP', invoice_id: id, invoice_status: null, failure_code: null, created_at: null, completed_at: null })
  it('?paid=1 proves nothing: nothing is asked, nothing is said', async () => {
    route.query = { paid: '1' }
    const paid = vi.fn()
    const { out, unmount } = await mount(() => useCheckoutReturn(paid))
    expect(out.state.value).toBeNull()
    expect(api.GET).not.toHaveBeenCalled()
    expect(paid).not.toHaveBeenCalled()
    unmount()
  })
  it('asks until the gateway has decided, through a failed request, then stops', async () => {
    route.query = { payment: id, paid: '0' }
    const paid = vi.fn()
    api.GET.mockResolvedValueOnce(ok(payment('pending'))).mockResolvedValueOnce(refused(503, 'unavailable')).mockResolvedValue(ok(payment('paid')))
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    try {
      const { out, unmount } = await mount(() => useCheckoutReturn(paid))
      expect(out.state.value).toBe('checking')
      await vi.advanceTimersByTimeAsync(60_000)
      expect(out.state.value).toBe('paid')
      expect(paid).toHaveBeenCalledTimes(1)
      expect(api.GET).toHaveBeenCalledTimes(3)
      unmount()
    } finally { vi.useRealTimers() }
  })
  it('a payment that is never decided: the page stops asking, and asks again when told to', async () => {
    route.query = { payment: id }
    api.GET.mockResolvedValue(ok(payment('pending')))
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    try {
      const { out, unmount } = await mount(() => useCheckoutReturn(() => {}))
      await vi.advanceTimersByTimeAsync(3_600_000)
      expect([out.state.value, out.stopped.value]).toEqual(['checking', true])
      const asked = api.GET.mock.calls.length
      expect(asked).toBe(CHECKOUT_ASKS)
      await vi.advanceTimersByTimeAsync(3_600_000)
      expect(api.GET).toHaveBeenCalledTimes(asked)
      api.GET.mockResolvedValue(ok(payment('paid')))
      out.check()
      await vi.advanceTimersByTimeAsync(0)
      expect([out.state.value, out.stopped.value]).toEqual(['paid', false])
      unmount()
    } finally { vi.useRealTimers() }
  })
  it('another workspace\'s payment is not a failed one', async () => {
    route.query = { payment: id }
    api.GET.mockResolvedValue(refused(404, 'not-found'))
    const { out, unmount } = await mount(() => useCheckoutReturn(() => {}))
    await vi.waitFor(() => expect(out.state.value).toBe('unknown'))
    unmount()
  })
})
