import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import { defineComponent, h, nextTick, ref } from 'vue'
import { useConversation } from '../../layers/inbox/composables/useInbox'
import type { RealtimeEvent } from '../../app/utils/realtime'

// What a customer and a shop write to each other shows and leaves in the order it was written.
type Answer = { method: string; path: string; options: { params?: { query?: { cursor?: string } }; body?: { text?: string } }; resolve: (body: unknown) => void; reject: (e: unknown) => void }
const { asked, listeners } = vi.hoisted(() => ({ asked: [] as Answer[], listeners: [] as ((e: RealtimeEvent) => void)[] }))
mockNuxtImport('useApi', () => () => {
  const ask = (method: string) => (path: string, options: Answer['options']) => new Promise((resolve, reject) => asked.push({ method, path, options, resolve, reject }))
  return { GET: ask('GET'), POST: ask('POST'), PATCH: ask('PATCH'), DELETE: ask('DELETE') }
})
mockNuxtImport('call', () => (p: Promise<unknown>) => p)
mockNuxtImport('inWorkspace', () => () => ({ header: { 'X-Workspace-Id': 'w1' } }))
mockNuxtImport('onRealtime', () => (fn: (e: RealtimeEvent) => void) => void listeners.push(fn))

const settled = async () => { for (let i = 0; i < 25; i++) await nextTick() }
const take = (match: (a: Answer) => boolean) => { const i = asked.findIndex(match); if (i < 0) throw new Error('not asked'); return asked.splice(i, 1)[0]! }
const tell = async (e: RealtimeEvent) => { listeners.forEach((fn) => fn(e)); await new Promise((r) => setTimeout(r, 300)); await settled() } // a burst of events settles first
const posts = () => asked.filter((a) => a.method === 'POST' && a.path.endsWith('/messages')).map((a) => a.options.body?.text)
const conversation = { id: 'a', unread_count: 0, contact: { id: 'c-a', name: 'Mona' } }
const message = (n: number) => ({ id: `m-${n}`, direction: 'in', created_at: `2026-12-23T10:00:${String(n).padStart(2, '0')}+00:00` })
async function answer(ns: number[], next: string | null = null, cursor?: string) {
  if (!cursor) take((a) => a.method === 'GET' && a.path.endsWith('{conversation}')).resolve({ data: conversation })
  take((a) => a.method === 'GET' && a.path.endsWith('/messages') && a.options.params?.query?.cursor === cursor).resolve({ data: ns.map(message), notes: [], meta: { next_cursor: next } })
  await settled()
}
async function mount() {
  let out!: ReturnType<typeof useConversation>
  const w = await mountSuspended(defineComponent({ setup() { out = useConversation(ref<string | null>('a')); return () => h('div') } }))
  return { chat: out, unmount: () => w.unmount() }
}
const shown = (chat: ReturnType<typeof useConversation>) => chat.messages.value.map((m) => m.id)
beforeEach(() => { asked.length = 0; listeners.length = 0 })

describe('replies', () => {
  it('leave one after the other: the next waits for the answer to the one before', async () => {
    const { chat, unmount } = await mount()
    await answer([1])
    const all = ['one', 'two', 'three'].map((t) => chat.send(t, t))
    await settled()
    expect(posts()).toEqual(['one'])
    expect(shown(chat)).toEqual(['local-three', 'local-two', 'local-one', 'm-1']) // all on the screen at once
    for (const [i, t] of ['one', 'two', 'three'].entries()) {
      expect(posts()).toEqual([t])
      take((a) => a.method === 'POST').resolve({ data: { id: `s-${i}`, direction: 'out' } })
      await settled()
    }
    await Promise.all(all)
    expect(shown(chat)).toEqual(['s-2', 's-1', 's-0', 'm-1'])
    unmount()
  })

  it('a refused one holds back what was written after it, and the next one written goes', async () => {
    const { chat, unmount } = await mount()
    await answer([1])
    const [one, two] = ['one', 'two'].map((t) => chat.send(t, t).then(() => 'sent', () => 'refused'))
    await settled()
    take((a) => a.method === 'POST').reject(new Error('offline'))
    expect(await Promise.all([one, two])).toEqual(['refused', 'refused'])
    expect(posts()).toEqual([])
    expect(chat.messages.value.filter((m) => m.local?.state === 'failed').map((m) => m.id)).toEqual(['local-two', 'local-one'])
    const again = chat.send('one', 'one')
    await settled()
    expect(posts()).toEqual(['one'])
    take((a) => a.method === 'POST').resolve({ data: { id: 's-1', direction: 'out' } })
    await again
    chat.discard('local-two')
    unmount()
  })
})

describe('a message that comes late', () => {
  const event = (late?: string): RealtimeEvent => ({ type: 'conversation.updated', id: 'a', status: 'open', assignee_id: null, unread_count: 1, last_message_at: '2026-12-23T10:00:09+00:00', ...(late ? { late_message_at: late } : {}) })

  it('takes its place among the pages already read', async () => {
    const { chat, unmount } = await mount()
    await answer([9, 8], 'p2')
    void chat.loadOlder()
    await settled()
    await answer([7, 5], 'p3', 'p2')
    await tell(event('2026-12-23T10:00:06+00:00'))
    await answer([9, 8], 'p2')
    await answer([7, 6, 5], 'p3b', 'p2')
    expect(shown(chat)).toEqual(['m-9', 'm-8', 'm-7', 'm-6', 'm-5'])
    unmount()
  })

  it('asks for no more than the newest page when nothing came late, and keeps what is of the same second', async () => {
    const { chat, unmount } = await mount()
    await answer([9, 8], 'p2')
    void chat.loadOlder()
    await settled()
    take((a) => a.options.params?.query?.cursor === 'p2').resolve({ data: [{ ...message(8), id: 'm-7b' }], notes: [], meta: { next_cursor: null } })
    await settled()
    await tell(event())
    await answer([9, 8], 'p2')
    expect(asked.filter((a) => a.path.endsWith('/messages'))).toEqual([])
    expect(shown(chat)).toEqual(['m-9', 'm-8', 'm-7b'])
    unmount()
  })
})
