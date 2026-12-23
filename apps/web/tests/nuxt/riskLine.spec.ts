import { expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { computed } from 'vue'
import HomeNext from '../../layers/orders/components/HomeNext.vue'
import { useSessionStore } from '../../app/stores/session'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
mockNuxtImport('useApi', () => () => ({ GET: get }))
mockNuxtImport('usePermissions', () => () => ({ can: () => true, loaded: computed(() => true), settled: computed(() => true) }))
mockNuxtImport('useFeatures', () => () => ({ enabled: () => true, optIn: () => true, loaded: computed(() => true) }))

it('says "high risk" on Home by the shop\'s own line, not the one a shop starts with', async () => {
  useSessionStore().workspaceId = 'w1'
  get.mockResolvedValue({ data: { data: { risk_bands: { high_from: 40, medium_from: 20 } } }, response: new Response(null, { status: 200 }) })
  const item = (id: string, risk: number) => ({ id, kind: 'confirm', orderId: id, number: `#${id}`, name: 'Mona', risk, waiting: 60 })
  const w = await mountSuspended(HomeNext, { props: { items: [item('1', 45), item('2', 39)] as never, playing: [], canConfirm: true, canUpdate: true, canReply: true, callQueue: false } })
  await vi.waitFor(() => expect(w.text()).toContain('45'))
  expect(w.text()).not.toContain('39')
  expect(get.mock.calls.filter(([path]) => path === '/confirmation/summary')).toHaveLength(1)
  w.unmount()
})
