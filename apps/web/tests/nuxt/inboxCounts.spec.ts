import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { defineComponent, h } from 'vue'
import { useInboxCounts } from '../../layers/inbox/composables/useInboxCounts'
import { useSessionStore } from '../../app/stores/session'

const { api } = vi.hoisted(() => ({ api: { GET: vi.fn() } }))
mockNuxtImport('useApi', () => () => api)
let state: DocumentVisibilityState = 'hidden'

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'Date'] })
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => state)
  useSessionStore().workspaceId = 'w1'
  api.GET.mockResolvedValue({ data: { data: { total: 3 }, meta: { refresh_after: 5 } }, response: new Response(null, { status: 200 }) })
})
afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks() })

it('an inbox opened in a tab behind asks for its numbers the moment somebody looks, and once more', async () => {
  const w = await mountSuspended(defineComponent({ setup() { useInboxCounts(); return () => h('div') } }))
  await vi.advanceTimersByTimeAsync(5_100) // both of a page's first two turns came while nobody looked
  expect(api.GET).not.toHaveBeenCalled()
  state = 'visible'
  document.dispatchEvent(new Event('visibilitychange'))
  await vi.advanceTimersByTimeAsync(10)
  expect(api.GET).toHaveBeenCalledTimes(1)
  await vi.advanceTimersByTimeAsync(5_000)
  expect(api.GET).toHaveBeenCalledTimes(2)
  w.unmount()
})
