import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { defineComponent, h, ref } from 'vue'
import { useBoard } from '../../layers/confirmations/composables/useBoard'
import { useOrdersById } from '../../layers/orders/composables/useOrdersById'
import { useSessionStore } from '../../app/stores/session'
import { emptyFilters } from '../../layers/confirmations/utils/board'

// What the board sends when it confirms, cancels or reminds: never twice, never an order that is not on screen, and
// the truth after a failure halfway.
const { api } = vi.hoisted(() => ({ api: { GET: vi.fn(), POST: vi.fn() } }))
mockNuxtImport('useApi', () => () => api)

const ids = Array.from({ length: 230 }, (_, i) => `00000000-0000-4000-8000-${String(i).padStart(12, '0')}`)
let stock: { id: string; status: string }[] = []
const ok = (data: unknown, more = {}) => ({ data: { data, ...more }, response: new Response(null, { status: 200 }) })
const refused = (status: number, code: string, headers = {}) => ({ error: { status, code }, response: new Response(null, { status, headers }) })
type Bulk = { params: { header: Record<string, string> }; body: { action: string; order_ids: string[] } }
const sent = () => api.POST.mock.calls.filter(([path]) => path === '/confirmation/bulk').map(([, o]) => o as Bulk)

async function board() {
  let b!: ReturnType<typeof useBoard>
  const wrapper = await mountSuspended(defineComponent({ setup() { b = useBoard(ref(emptyFilters('new'))); return () => h('div') } }))
  await vi.waitFor(() => expect(b.rows.value.length).toBe(stock.length))
  return { b, wrapper }
}

beforeEach(() => {
  useSessionStore().workspaceId = 'w1'
  api.GET.mockReset()
  api.POST.mockReset()
  stock = ids.map((id) => ({ id, status: 'new' }))
  api.GET.mockImplementation(async (path: string) => (path === '/orders/board' ? ok(stock, { counts: { new: stock.length }, meta: { next_cursor: null } }) : ok({})))
})

describe('confirm one order', () => {
  it('a second press while the first is on its way sends nothing, and says so', async () => {
    const { b, wrapper } = await board()
    let answer!: (v: unknown) => void
    api.POST.mockImplementation(() => new Promise((r) => (answer = r)))
    const order = b.rows.value[0]!
    const first = b.single(order, 'confirm')
    expect(await b.single(order, 'confirm')).toBe(false)
    expect(await b.single(order, 'cancel')).toBe(false)
    expect(api.POST).toHaveBeenCalledTimes(1)
    stock = stock.slice(1)
    answer(ok({}))
    expect(await first).toBe(true)
    wrapper.unmount()
  })
  it('a refusal puts the order and the counts back', async () => {
    const { b, wrapper } = await board()
    api.POST.mockResolvedValue(refused(409, 'order-on-hold'))
    await expect(b.single(b.rows.value[3]!, 'confirm')).rejects.toMatchObject({ code: 'order-on-hold' })
    expect(b.rows.value[3]!.id).toBe(ids[3])
    expect(b.counts.value.new).toBe(230)
    wrapper.unmount()
  })
})

describe('bulk', () => {
  it('sends every ticked order, a hundred at a time, and nothing that is not on screen', async () => {
    const { b, wrapper } = await board()
    api.POST.mockImplementation(async (_: string, o: Bulk) => ok(o.body.order_ids.map((order_id) => ({ order_id, result: 'ok' }))))
    b.selected.value = new Set([...ids, 'somebody-elses-order'])
    const s = await b.bulk('confirm')
    expect(sent().map((r) => r.body.order_ids.length)).toEqual([100, 100, 30])
    expect(sent().flatMap((r) => r.body.order_ids)).toEqual(ids)
    expect(s!.done).toBe(230)
    wrapper.unmount()
  })
  it('a failure halfway reports what went through and leaves the rest ticked', async () => {
    const { b, wrapper } = await board()
    api.POST.mockImplementationOnce(async (_: string, o: Bulk) => { stock = stock.slice(100); return ok(o.body.order_ids.map((order_id) => ({ order_id, result: 'ok' }))) }).mockRejectedValueOnce(new Error('offline'))
    b.selected.value = new Set(ids)
    const s = await b.bulk('confirm')
    expect(s!.done).toBe(100)
    expect(s!.stopped).toMatchObject({ status: 0 })
    expect([...b.selected.value]).toEqual(ids.slice(100))
    wrapper.unmount()
  })
  it('trying again after a lost answer is the same attempt (nobody is reminded twice); another one is new', async () => {
    const { b, wrapper } = await board()
    b.selected.value = new Set(ids.slice(0, 2))
    api.POST.mockRejectedValueOnce(new Error('offline'))
    await expect(b.bulk('remind')).rejects.toMatchObject({ status: 0 })
    api.POST.mockImplementation(async (_: string, o: Bulk) => ok(o.body.order_ids.map((order_id) => ({ order_id, result: 'sent' }))))
    await b.bulk('remind')
    b.selected.value = new Set(ids.slice(0, 2))
    await b.bulk('remind')
    const keys = sent().map((r) => r.params.header['Idempotency-Key'])
    expect(keys[1]).toBe(keys[0])
    expect(keys[2]).not.toBe(keys[1])
    wrapper.unmount()
  })
})

describe('a page of labels', () => {
  const read = (n: number) => {
    let orders!: ReturnType<typeof useOrdersById>
    const mounted = mountSuspended(defineComponent({ setup() { orders = useOrdersById(() => ids.slice(0, n)); return () => h('div') } }))
    return mounted.then((wrapper) => ({ orders, wrapper }))
  }
  const asked = () => api.GET.mock.calls.filter(([path]) => path === '/orders/by-ids').map(([, o]) => (o as { params: { query: { ids: string } } }).params.query.ids.split(','))
  it('is one request; it waits out the rate limit and names what is not there', async () => {
    let tries = 0
    api.GET.mockImplementation(async (path: string, o: { params: { query: { ids: string } } }) => {
      if (path !== '/orders/by-ids') return ok({})
      if (++tries === 1) return refused(429, 'rate-limited', { 'Retry-After': '0' })
      return ok(o.params.query.ids.split(',').filter((id) => id !== ids[2]).map((id) => ({ id })), { meta: { missing: [ids[2]] } })
    })
    const { orders, wrapper } = await read(4)
    await vi.waitFor(() => expect(orders.pending.value).toBe(false), { timeout: 5000 })
    expect(ids.slice(0, 4).map((id) => orders.get(id)?.id ?? null)).toEqual([ids[0], ids[1], null, ids[3]])
    expect(orders.missing.value).toEqual([ids[2]])
    expect(asked()).toEqual([ids.slice(0, 4), ids.slice(0, 4)])
    wrapper.unmount()
  })
  it('asks for a hundred at a time, and an answer for the workspace just left is dropped', async () => {
    const answers: ((v: unknown) => void)[] = []
    api.GET.mockImplementation((path: string) => (path === '/orders/by-ids' ? new Promise((r) => answers.push(r)) : Promise.resolve(ok({}))))
    const { orders, wrapper } = await read(150)
    expect(asked().map((l) => l.length)).toEqual([100, 50])
    useSessionStore().workspaceId = 'w2'
    await vi.waitFor(() => expect(answers.length).toBe(4))
    answers[0]!(ok([{ id: ids[0] }], { meta: { missing: [] } }))
    await new Promise((r) => setTimeout(r, 20))
    expect(orders.get(ids[0]!)).toBeUndefined()
    wrapper.unmount()
  })
})
