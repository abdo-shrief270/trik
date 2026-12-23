import { afterEach, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { computed, defineComponent, h, nextTick } from 'vue'
import { useDuplicatePairs } from '../../layers/inbox/composables/useCustomerMerge'
import { useSessionStore } from '../../app/stores/session'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
mockNuxtImport('useApi', () => () => ({ GET: get }))
mockNuxtImport('usePermissions', () => () => ({ can: () => true, loaded: computed(() => true), settled: computed(() => true) }))
mockNuxtImport('useFeatures', () => () => ({ enabled: () => true, optIn: () => true, view: () => 'on', loaded: computed(() => true), pending: computed(() => false) }))

afterEach(() => vi.useRealTimers())

it('shows what a scan found without a reload, then stops asking', async () => {
  useSessionStore().workspaceId = 'w1'
  const answer = (scan: object | null, open: number) => ({ data: { data: [], meta: { next_cursor: null, last_scan: scan, totals: { open, merged: 0, dismissed: 0 } } }, response: new Response(null, { status: 200 }) })
  get.mockResolvedValue(answer(null, 0))
  let list!: ReturnType<typeof useDuplicatePairs>
  const w = await mountSuspended(defineComponent({ setup() { list = useDuplicatePairs(() => 'open'); return () => h('div') } }))
  await vi.waitFor(() => expect(list.loading.value).toBe(false))
  vi.useFakeTimers()
  list.followScan()
  await vi.advanceTimersByTimeAsync(2000) // still running
  expect(list.lastScan.value).toBeNull()
  get.mockResolvedValue(answer({ at: '2026-12-23T10:00:00Z', customers: 12 }, 3))
  await vi.advanceTimersByTimeAsync(3000)
  await nextTick()
  expect(list.lastScan.value?.customers).toBe(12)
  expect(list.totals.value?.open).toBe(3)
  const asked = get.mock.calls.length
  await vi.advanceTimersByTimeAsync(300_000)
  expect(get.mock.calls.length).toBe(asked)
  w.unmount()
})
