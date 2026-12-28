import { beforeEach, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import ConnectionPanel from '../../layers/settings/components/ConnectionPanel.vue'
import { useSessionStore } from '../../app/stores/session'

// The secret of a courier just connected is shown once, with where to paste it: at Bosta, not at "bosta".
const { api } = vi.hoisted(() => ({ api: { GET: vi.fn(), POST: vi.fn() } }))
mockNuxtImport('useApi', () => () => api)
const ok = (data: unknown) => ({ data: { data }, response: new Response(null, { status: 200 }) })

beforeEach(() => {
  useSessionStore().workspaceId = 'w1'
  api.GET.mockResolvedValue(ok([]))
  api.POST.mockResolvedValue(ok({ id: 'a1', provider: 'bosta', name: 'Bosta', webhook_url: 'https://api.trik.test/x', webhook_secret: 'shown-once' }))
})

it('says where the secret goes by the courier\'s name, also once the list has the new account', async () => {
  const wrapper = await mountSuspended(ConnectionPanel, { attachTo: document.body, props: { kind: 'courier' as const, account: null, providers: [{ key: 'bosta', name: 'Bosta', credentials: ['api_key'] }], mayEdit: true } })
  await wrapper.find('input[type=password]').setValue('a-key-of-the-seller')
  await wrapper.find('form').trigger('submit')
  await vi.waitFor(() => expect(document.body.textContent).toContain('shown-once'))
  // the list was read again meanwhile: a courier that is connected can't be chosen for a new account
  await wrapper.setProps({ providers: [] })
  expect(document.body.textContent).toContain('Paste it into Bosta next to the address')
  wrapper.unmount()
})
