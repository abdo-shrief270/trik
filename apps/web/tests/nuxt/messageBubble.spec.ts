import { describe, expect, it } from 'vitest'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import MessageBubble from '../../layers/inbox/components/MessageBubble.vue'

const base = { id: 'm1', direction: 'out', type: 'text', status: 'sent', created_at: '2026-12-15T10:00:00Z', content: { type: 'text', text: { body: 'hello' } } }

describe('MessageBubble sender label (#553)', () => {
  it('shows "Automatic" instead of a sender name for a message Trik sent on its own', async () => {
    const w = await mountSuspended(MessageBubble, { props: { message: { ...base, automatic: true } as never, senderName: 'Sara' } })
    const label = w.find('[data-automatic]')
    expect(label.exists()).toBe(true)
    expect(label.text()).toMatch(/^(Automatic|تلقائي)$/)
    expect(w.text()).not.toContain('Sara')
    w.unmount()
  })

  it('shows the sender name for a person\'s message', async () => {
    const w = await mountSuspended(MessageBubble, { props: { message: { ...base } as never, senderName: 'Sara' } })
    expect(w.find('[data-automatic]').exists()).toBe(false)
    expect(w.text()).toContain('Sara')
    w.unmount()
  })
})
