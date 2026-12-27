import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { asChange, changeDelay, createLiveFeed, settle } from '../../layers/ui/utils/live'

beforeEach(() => vi.useFakeTimers())
afterEach(() => vi.useRealTimers())

describe('"this changed"', () => {
  it('takes the area and the two times, and nothing else', () => {
    expect(asChange({ type: 'changed', area: 'campaigns', again: 2100, spread: 1500, id: 'x' })).toEqual({ type: 'changed', area: 'campaigns', again: 2100, spread: 1500 })
    expect(asChange({ type: 'changed', area: 'features', again: 'soon', spread: -1 })).toEqual({ type: 'changed', area: 'features' })
    expect(asChange({ type: 'changed', area: 'features', again: 9e9 })?.again).toBe(30_000) // never put off for ever
    for (const x of [null, 'changed', { type: 'changed' }, { type: 'order.updated', area: 'orders' }]) expect(asChange(x)).toBeNull()
    expect(changeDelay({ again: 2100 })).toBe(2100)
    expect(changeDelay({ spread: 1500 }, () => 0.5)).toBe(750)
  })
})

describe('settle', () => {
  it('does not wait for the end of a burst that has none', () => {
    const fn = vi.fn()
    const soon = settle(fn, 400)
    for (let i = 0; i < 100; i++) { // a campaign: something every 100 ms for 10 seconds
      soon()
      vi.advanceTimersByTime(100)
    }
    expect(fn.mock.calls.length).toBeGreaterThanOrEqual(4)
    expect(fn.mock.calls.length).toBeLessThanOrEqual(6)
  })
})

describe('createLiveFeed', () => {
  const start = (ms = 0, opts = {}) => {
    const at: number[] = []
    const feed = createLiveFeed(async () => {
      at.push(Date.now() - zero)
      if (ms) await new Promise((r) => setTimeout(r, ms))
    }, opts)
    const zero = Date.now()
    return { at, feed }
  }

  it('reads soon after a hint, once for several', async () => {
    const { at, feed } = start()
    feed.poke()
    feed.poke()
    await vi.advanceTimersByTimeAsync(5000)
    expect(at).toEqual([200])
  })

  it('looks once more when a burst says when it is complete', async () => {
    const { at, feed } = start()
    feed.poke()
    await vi.advanceTimersByTimeAsync(300)
    feed.poke(2100)
    await vi.advanceTimersByTimeAsync(10_000)
    expect(at).toEqual([200, 2400])
  })

  it('misses nothing that changed while it was reading, and never reads twice at a time', async () => {
    const { at, feed } = start(800)
    feed.poke()
    await vi.advanceTimersByTimeAsync(500) // reading since 200
    feed.poke()
    await vi.advanceTimersByTimeAsync(10_000)
    expect(at).toEqual([200, 1200])
  })

  it('asks less often for as long as a burst goes on, and fast again after it', async () => {
    const { at, feed } = start()
    for (let i = 0; i < 300; i++) {
      feed.poke()
      await vi.advanceTimersByTimeAsync(100)
    }
    expect(at.length).toBeGreaterThan(8)
    expect(at.length).toBeLessThan(14) // 30 seconds, one every three at last
    await vi.advanceTimersByTimeAsync(10_000)
    const before = at.length
    feed.poke()
    await vi.advanceTimersByTimeAsync(250)
    expect(at.length).toBe(before + 1)
  })

  it('tries again after a read that failed, with longer pauses, and gives up after a while', async () => {
    const at: number[] = []
    let away = true
    const feed = createLiveFeed(() => { at.push(Date.now()); if (away) throw new Error('away') }, { now: Date.now })
    const zero = Date.now()
    feed.poke()
    await vi.advanceTimersByTimeAsync(16_000)
    expect(at.map((t) => t - zero)).toEqual([200, 5_200, 15_200])
    away = false
    await vi.advanceTimersByTimeAsync(600_000)
    expect(at).toHaveLength(4) // answered: nothing more to ask
    away = true
    feed.poke()
    await vi.advanceTimersByTimeAsync(3_600_000)
    expect(at).toHaveLength(10) // once, and five times more
    feed.stop()
  })

  it('stays usable after a failure, and still after stop()', async () => {
    let n = 0
    const feed = createLiveFeed(() => { n++; throw new Error('away') })
    feed.poke()
    await vi.advanceTimersByTimeAsync(1500)
    feed.poke()
    await vi.advanceTimersByTimeAsync(1500)
    expect(n).toBe(2)
    feed.stop()
    feed.poke()
    await vi.advanceTimersByTimeAsync(5000)
    expect(n).toBe(2)
  })
})
