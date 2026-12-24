// @vitest-environment nuxt
import { mountSuspended } from '@nuxt/test-utils/runtime'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import CantLoad from '../../app/components/CantLoad.vue'

// "Slow down" on /auth/me: the panel comes back by itself when the server said, not 20 seconds later
describe('the panel shown when Trik cannot open', () => {
  beforeEach(() => { vi.useFakeTimers(); vi.spyOn(Math, 'random').mockReturnValue(0) })
  afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks() })

  it.each([['busy', 6, 6], ['busy', undefined, 20], ['unreachable', undefined, 20], ['updating', 90, 90]] as const)('%s, asked to wait %s: tries again after %s seconds', async (kind, wait, seconds) => {
    const panel = await mountSuspended(CantLoad, { props: { kind, wait, retrying: false } })
    await vi.advanceTimersByTimeAsync((seconds - 1) * 1000)
    expect(panel.emitted('retry')).toBeUndefined()
    await vi.advanceTimersByTimeAsync(1500)
    expect(panel.emitted('retry')).toHaveLength(1)
    panel.unmount()
  })
})
