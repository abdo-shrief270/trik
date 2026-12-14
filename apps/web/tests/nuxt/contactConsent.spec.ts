import { describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import ContactConsent from '../../layers/campaigns/components/ContactConsent.vue'

// Regression (#534): the panel's `watch(..., load, { immediate: true })` ran `load` before the refs it touches were
// declared, a ReferenceError (temporal dead zone) that crashed the inbox's customer panel on mount.
const { can } = vi.hoisted(() => ({ can: vi.fn(() => false) }))
mockNuxtImport('usePermissions', () => () => ({ can }))

describe('ContactConsent', () => {
  it('mounts with an immediate watcher without a ReferenceError (no contact: nothing shown)', async () => {
    const wrapper = await mountSuspended(ContactConsent, { props: { contactId: null } })
    expect(wrapper.html()).not.toContain('ReferenceError')
    wrapper.unmount()
  })

  it('mounts for a contact the member may not see (hidden state)', async () => {
    const wrapper = await mountSuspended(ContactConsent, { props: { contactId: 'c1' } })
    expect(wrapper.find('button').exists()).toBe(false)
    wrapper.unmount()
  })
})
