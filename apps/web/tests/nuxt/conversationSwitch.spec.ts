import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import { defineComponent, h, nextTick, ref } from 'vue'
import { useConversation, useConversationList } from '../../layers/inbox/composables/useInbox'

// Answers that arrive after another chat was opened must never show in that chat: its header would name one customer
// while the reply goes to the other.
type Answer = { path: string; options: { params?: { path?: { conversation?: string }; query?: Record<string, unknown> } }; resolve: (body: unknown) => void; reject: (e: unknown) => void }
const { asked } = vi.hoisted(() => ({ asked: [] as Answer[] }))
mockNuxtImport('useApi', () => () => {
  const ask = (path: string, options: Answer['options']) => new Promise((resolve, reject) => asked.push({ path, options, resolve, reject }))
  return { GET: ask, POST: ask, PATCH: ask, DELETE: ask }
})
mockNuxtImport('call', () => (p: Promise<unknown>) => p)
mockNuxtImport('inWorkspace', () => () => ({ header: { 'X-Workspace-Id': 'w1' } }))

const settle = async () => { for (let i = 0; i < 6; i++) await nextTick() }
const take = (match: (a: Answer) => boolean) => asked.splice(asked.findIndex(match), 1)[0]!
const conversation = (id: string) => ({ id, unread_count: 0, contact: { id: `c-${id}`, name: `Customer ${id}` } })
async function answerOpen(id: string, next: string | null = null) {
  take((a) => a.path.endsWith('{conversation}') && a.options.params?.path?.conversation === id).resolve({ data: conversation(id) })
  take((a) => a.path.endsWith('/messages') && a.options.params?.path?.conversation === id).resolve({ data: [{ id: `m-${id}`, direction: 'in', created_at: '2026-12-23T10:00:00Z' }], notes: [], meta: { next_cursor: next } })
  await settle()
}
async function mount<T>(setup: () => T) {
  let out!: T
  const w = await mountSuspended(defineComponent({ setup() { out = setup(); return () => h('div') } }))
  return { out, unmount: () => w.unmount() }
}
beforeEach(() => { asked.length = 0 })

describe('switching chats while something is on its way', () => {
  it('an update, an older page and a failed message of the first chat stay out of the second', async () => {
    const id = ref<string | null>('a')
    const { out: chat, unmount } = await mount(() => useConversation(id))
    await answerOpen('a', 'cursor')

    const update = chat.update({ status: 'closed' })
    const older = chat.loadOlder()
    const send = chat.send('for customer a', 'key-1').catch(() => 'refused')
    await settle()
    const patch = take((a) => a.path.endsWith('{conversation}'))
    const page = take((a) => !!a.options.params?.query?.cursor)
    const post = take((a) => a.path.endsWith('/messages'))

    id.value = 'b'
    await settle()
    await answerOpen('b')
    patch.resolve({ data: conversation('a') })
    page.resolve({ data: [{ id: 'old-a', direction: 'in', created_at: '2026-12-22T10:00:00Z' }], notes: [], order_events: [{ id: 'ev-a', type: 'created', order_id: 'o-a', order_number: '1', actor_id: null, data: {}, at: '2026-12-22T10:00:00Z' }], payments: [{ id: 'pay-a', at: '2026-12-22T10:00:00Z' }], meta: { next_cursor: null } })
    post.reject(new Error('offline'))
    await Promise.all([update, older, send])
    await settle()

    expect(chat.conversation.value?.id).toBe('b')
    expect(chat.messages.value.map((m) => m.id)).toEqual(['m-b'])
    expect([chat.orderEvents.value, chat.payments.value]).toEqual([[], []]) // another customer's orders and payments

    // back in the first chat, the message waits with the same key, to be tried again
    id.value = 'a'
    await settle()
    await answerOpen('a')
    expect(chat.messages.value.map((m) => m.id)).toEqual(['local-key-1', 'm-a'])
    expect(chat.messages.value[0]?.local).toMatchObject({ state: 'failed', key: 'key-1', text: 'for customer a' })
    chat.discard('local-key-1')
    expect(chat.messages.value.map((m) => m.id)).toEqual(['m-a'])
    unmount()
  })

  it('a failed first chat does not put its error on the second', async () => {
    const id = ref<string | null>('a')
    const { out: chat, unmount } = await mount(() => useConversation(id))
    const first = [take(() => true), take(() => true)]
    id.value = 'b'
    await settle()
    first.forEach((a) => a.reject(new Error('offline')))
    await settle()
    expect(chat.error.value).toBeNull()
    expect(chat.loading.value).toBe(true)
    unmount()
  })
})

describe('the list', () => {
  it('drops a next page of the filter before, and keeps its rows when one fails', async () => {
    const filters = ref<{ status: 'open' | 'closed' }>({ status: 'open' })
    const { out: list, unmount } = await mount(() => useConversationList(filters))
    take(() => true).resolve({ data: [conversation('a')], meta: { next_cursor: 'n' } })
    await settle()
    const more = list.loadMore()
    await settle()
    const late = take(() => true)
    filters.value = { status: 'closed' }
    await settle()
    take(() => true).resolve({ data: [conversation('z')], meta: { next_cursor: 'n2' } })
    await settle()
    late.resolve({ data: [conversation('b')], meta: { next_cursor: null } })
    await more
    expect(list.items.value.map((c) => c.id)).toEqual(['z'])

    const failing = list.loadMore()
    await settle()
    take(() => true).reject(new Error('offline'))
    await failing
    expect(list.items.value.map((c) => c.id)).toEqual(['z'])
    expect([list.error.value, list.moreFailed.value, list.loading.value]).toEqual([null, true, false])
    unmount()
  })

  it('asks for the orders once the person is linked to a customer', async () => {
    const id = ref<string | null>('a')
    const { out: chat, unmount } = await mount(() => useConversation(id))
    const about = (contact: object | null) => {
      take((a) => a.path.endsWith('{conversation}')).resolve({ data: { ...conversation('a'), contact } })
      take((a) => a.path.endsWith('/messages')).resolve({ data: [], notes: [], meta: { next_cursor: null } })
    }
    about(null) // someone of the website chat
    await settle()
    expect(asked.filter((a) => a.path.endsWith('/orders'))).toEqual([])
    expect(chat.orders.value).toEqual([])

    // the team links them: the chat is read again after the orders were asked for (inbox/index.vue, customerChanged)
    chat.reloadOrders()
    await new Promise((r) => setTimeout(r, 450))
    void chat.refresh()
    await settle()
    about({ id: 'c-1', name: 'Mona' })
    await settle()
    take((a) => a.path.endsWith('/orders')).resolve({ data: [{ id: 'o-1' }] })
    await settle()
    expect(chat.orders.value?.map((o) => o.id)).toEqual(['o-1'])
    unmount()
  })
})
