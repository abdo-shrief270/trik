import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { asEvent, settle } from '../../app/utils/realtime'

describe('asEvent', () => {
  it('accepts our message types and ignores anything else', () => {
    expect(asEvent({ type: 'badges.updated', workspace_id: 'w', unread: 3, assigned_to_me: 1 })).toMatchObject({ type: 'badges.updated' })
    expect(asEvent({ type: 'conversation.updated', id: 'c' })?.type).toBe('conversation.updated')
    expect(asEvent({ type: 'order.updated', id: 'o' })?.type).toBe('order.updated')
    expect(asEvent({ type: 'confirmation.escalated', order_id: 'o' })?.type).toBe('confirmation.escalated')
    expect(asEvent({ type: 'delivery_rescue.needs_agent', rescue_id: 'r' })?.type).toBe('delivery_rescue.needs_agent')
    expect(asEvent({ type: 'resync' })).toBeNull() // only the client makes those
    expect(asEvent({ type: 'something.else' })).toBeNull()
    expect(asEvent('conversation.updated')).toBeNull()
    expect(asEvent(null)).toBeNull()
  })
})

describe('settle', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('turns a burst of calls into one, after the last', () => {
    const fn = vi.fn()
    const soon = settle(fn, 400)
    soon()
    vi.advanceTimersByTime(300)
    soon()
    soon()
    vi.advanceTimersByTime(399)
    expect(fn).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(fn).toHaveBeenCalledTimes(1)
  })
})
