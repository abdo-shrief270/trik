import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref, type EffectScope } from 'vue'
import { useLive, type LiveOptions } from '../../layers/ui/composables/useLive'
import { asChange, changeDelay, createLiveFeed } from '../../layers/ui/utils/live'

/** How old what is on a screen may get: without a connection, and with one for what the server can't tell. */
describe('useLive reads by the clock', () => {
  const connected = ref(true)
  let scope: EffectScope
  let hidden = false
  beforeEach(() => {
    vi.useFakeTimers()
    hidden = false
    vi.stubGlobal('document', { get visibilityState() { return hidden ? 'hidden' : 'visible' }, addEventListener: () => {}, removeEventListener: () => {} })
    for (const [name, value] of Object.entries({ asChange, changeDelay, createLiveFeed, liveConnected: connected, onLive: () => {} })) vi.stubGlobal(name, value)
    scope = effectScope()
  })
  afterEach(() => {
    scope.stop()
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })
  async function readsIn(minutes: number, online: boolean, opts: LiveOptions) {
    connected.value = online
    const read = vi.fn(async () => {})
    scope.run(() => useLive('health', read, opts))
    await vi.advanceTimersByTimeAsync(minutes * 60_000)
    return read.mock.calls.length
  }

  it('not while connected, unless the screen says how often', async () => {
    expect(await readsIn(30, true, {})).toBe(0)
    expect(await readsIn(30, true, { every: 300_000, gap: 30_000 })).toBeGreaterThanOrEqual(5)
    expect(await readsIn(30, true, { every: 300_000, gap: 30_000 })).toBeLessThanOrEqual(6)
  })

  it('without a connection by whichever comes first, and never when both are off', async () => {
    const slow = await readsIn(30, false, { every: 300_000 })
    expect(slow).toBeGreaterThan(20) // every minute
    expect(await readsIn(30, false, { poll: 0, every: 300_000 })).toBeLessThanOrEqual(6)
    expect(await readsIn(30, false, { poll: 0 })).toBe(0)
  })

  it('not while nobody looks', async () => {
    hidden = true
    expect(await readsIn(30, true, { every: 15_000 })).toBe(0)
  })
})
