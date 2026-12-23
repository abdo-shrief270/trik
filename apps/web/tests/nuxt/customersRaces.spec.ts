import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import { defineComponent, h, nextTick, ref } from 'vue'
import { useCursorPages } from '../../layers/contacts/composables/useCursorPages'
import { useCustomerProfile } from '../../layers/contacts/composables/useCustomerTools'
import { useCustomerSearch } from '../../layers/contacts/composables/useCustomerSearch'
import { useDealBoard } from '../../layers/crm/composables/useDeals'
import type { Deal } from '../../layers/crm/utils/deals'

// Answers that arrive late: a profile of the customer picked before, a page read before a card moved, two moves of
// one deal, a refresh while the list is still loading.
type Answer = { path: string; options: { params?: { path?: Record<string, string>; query?: Record<string, unknown> }; body?: Record<string, unknown> }; resolve: (body: unknown) => void; reject: (e: unknown) => void }
const { asked } = vi.hoisted(() => ({ asked: [] as Answer[] }))
mockNuxtImport('useApi', () => () => {
  // the app's own start-up requests are not part of these tests: refused at once, or it would wait for them
  const ask = (path: string, options: Answer['options']) => (/^\/(contacts|crm)/.test(path) ? new Promise((resolve, reject) => asked.push({ path, options, resolve, reject })) : Promise.reject(new Error('offline')))
  return { GET: ask, POST: ask, PATCH: ask, DELETE: ask }
})
mockNuxtImport('call', () => (p: Promise<unknown>) => p)
mockNuxtImport('inWorkspace', () => () => ({ header: { 'X-Workspace-Id': 'w1' } }))

const settle = async () => { for (let i = 0; i < 10; i++) await nextTick() }
const take = (match: (a: Answer) => boolean) => {
  const i = asked.findIndex(match)
  if (i < 0) throw new Error(`not asked: ${match}`)
  return asked.splice(i, 1)[0]!
}
async function mount<T>(setup: () => T) {
  let out!: T
  const w = await mountSuspended(defineComponent({ setup() { out = setup(); return () => h('div') } }))
  return { out, unmount: () => w.unmount() }
}
beforeEach(() => { asked.length = 0 })

describe('a list read a page at a time', () => {
  const page = (ids: string[], next: string | null) => ({ data: ids.map((id) => ({ id })), next })

  it('a refresh keeps the pages that were loaded', async () => {
    const pages: Record<string, ReturnType<typeof page>> = { first: page(['a', 'b'], 'p2'), p2: page(['c', 'd'], 'p3'), p3: page(['e'], null) }
    const { out: list, unmount } = await mount(() => useCursorPages(async (cursor) => pages[cursor ?? 'first']!, () => 'key'))
    await settle()
    await list.more()
    expect(list.rows.value.map((r) => r.id)).toEqual(['a', 'b', 'c', 'd'])
    pages.first = page(['new', 'a'], 'p2') // a row came in: the pages shifted by one
    pages.p2 = page(['b', 'c'], 'p3')
    await list.reload(true)
    expect(list.rows.value.map((r) => r.id)).toEqual(['new', 'a', 'b', 'c'])
    expect(list.hasMore.value).toBe(true)
    unmount()
  })

  it('a refresh during the first load still shows it as loading, never as empty', async () => {
    const waiting: ((v: ReturnType<typeof page>) => void)[] = []
    const { out: list, unmount } = await mount(() => useCursorPages(() => new Promise<ReturnType<typeof page>>((r) => waiting.push(r)), () => 'key'))
    const refresh = list.reload(true)
    expect(list.loading.value).toBe(true)
    waiting[0]!(page(['old'], null))
    await settle()
    expect(list.rows.value).toEqual([])
    waiting[1]!(page(['a'], null))
    await refresh
    expect(list.rows.value.map((r) => r.id)).toEqual(['a'])
    expect(list.loading.value).toBe(false)
    unmount()
  })
})

describe('one customer', () => {
  it('a profile that answers after another was picked is dropped, and so is the older of two answers for the same one', async () => {
    const id = ref('a')
    const { out, unmount } = await mount(() => useCustomerProfile(() => id.value, () => true))
    const first = take((a) => a.options.params?.path?.contact === 'a')
    id.value = 'b'
    await settle()
    const second = take((a) => a.options.params?.path?.contact === 'b')
    second.resolve({ data: { id: 'b' } })
    first.resolve({ data: { id: 'a' } })
    await settle()
    expect(out.profile.value?.id).toBe('b')

    const again = out.load()
    const old = take(() => true)
    const last = out.load()
    take(() => true).resolve({ data: { id: 'b', name: 'new' } })
    old.resolve({ data: { id: 'b', name: 'old' } })
    await Promise.all([again, last])
    expect(out.profile.value?.name).toBe('new')
    unmount()
  })

  it('a search belongs to one person in one workspace', async () => {
    const session = useSessionStore()
    session.$patch({ user: { id: 'u1' }, workspaceId: 'w1' } as never)
    const { out: mine, unmount } = await mount(() => useCustomerSearch())
    mine.value = '01012345678'
    unmount()
    const back = await mount(() => useCustomerSearch())
    expect(back.out.value).toBe('01012345678')
    back.unmount()
    session.$patch({ user: { id: 'u2' } } as never)
    const other = await mount(() => useCustomerSearch())
    expect(other.out.value).toBe('')
    other.unmount()
  })
})

describe('the deals board', () => {
  const deal = (id: string, stage_id: string, over = {}) => ({ id, stage_id, title: id, value: 100, ...over }) as unknown as Deal
  async function board() {
    const m = await mount(() => useDealBoard(() => undefined))
    const load = async (stage: string, deals: Deal[]) => {
      const p = m.out.load(stage)
      take((a) => a.options.params?.query?.stage === stage).resolve({ data: deals, meta: { next_cursor: null } })
      await p
    }
    await load('new', [deal('x', 'new'), deal('d', 'new'), deal('y', 'new')])
    await load('talk', [deal('t', 'talk')])
    await load('won', [])
    return { ...m, ids: (stage: string) => m.out.column(stage).rows.map((d) => d.id) }
  }
  const moves = (a: Answer) => a.path.endsWith('/move')

  it('a refused move puts the card back where it was', async () => {
    const { out, ids, unmount } = await board()
    const move = out.move(deal('d', 'new'), { stage_id: 'talk' }).catch(() => 'refused')
    await settle()
    expect(ids('new')).toEqual(['x', 'y'])
    expect(ids('talk')).toEqual(['d', 't'])
    take(moves).reject(new Error('422'))
    expect(await move).toBe('refused')
    expect(ids('new')).toEqual(['x', 'd', 'y'])
    expect(ids('talk')).toEqual(['t'])
    unmount()
  })

  it('two moves of one deal go out in order, and the first answer does not pull it back', async () => {
    const { out, ids, unmount } = await board()
    const first = out.move(deal('d', 'new'), { stage_id: 'talk' })
    const second = out.move(deal('d', 'talk'), { stage_id: 'won' })
    await settle()
    expect(asked.filter(moves)).toHaveLength(1)
    take(moves).resolve({ data: deal('d', 'talk') })
    await first
    await settle()
    expect(ids('won')).toEqual(['d'])
    expect(ids('talk')).toEqual(['t'])
    take(moves).reject(new Error('offline'))
    await second.catch(() => {})
    expect(ids('talk')).toEqual(['d', 't']) // where the API has it, not where it started
    expect(ids('won')).toEqual([])
    unmount()
  })

  it('a page asked for before a move does not bring the card back', async () => {
    const { out, ids, unmount } = await board()
    const reload = out.load('new')
    const page = take((a) => a.options.params?.query?.stage === 'new')
    const move = out.move(deal('d', 'new'), { stage_id: 'talk' })
    page.resolve({ data: [deal('x', 'new'), deal('d', 'new'), deal('y', 'new')], meta: { next_cursor: null } })
    await reload
    expect(ids('new')).toEqual(['x', 'y'])
    expect(ids('talk')).toEqual(['d', 't'])
    take(moves).resolve({ data: deal('d', 'talk') })
    await move
    unmount()
  })
})
