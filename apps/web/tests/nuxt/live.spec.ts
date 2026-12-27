import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import { defineComponent, h } from 'vue'
import { liveAway, liveConnected, onLive, openLive, renewLive, type LiveMessage, type LiveTarget } from '../../layers/ui/composables/useLiveConnection'
import { useLive } from '../../layers/ui/composables/useLive'

// The live connection, against a stand-in for the `centrifuge` package that does what its events do.
class Fake {
  static all: Fake[] = []
  static alive = true
  on_: Record<string, (ctx: object) => void> = {}
  open = false
  constructor(public url: string, public options: { getToken: () => Promise<string> }) { Fake.all.push(this) }
  on(event: string, fn: (ctx: object) => void) { this.on_[event] = fn }
  fire(event: string, ctx: object = {}) { this.on_[event]?.(ctx) }
  connect() { this.fire('connecting') }
  disconnect() { this.open = false; this.fire('disconnected') }
  rpc() { return Promise.reject(Fake.alive ? { code: 108 } : { code: 1 }) }
  up(recovered = false) { this.open = true; this.fire('connected'); this.fire('subscribed', { recovered }) }
  say(data: object) { this.fire('publication', { data }) }
}
const target = (key: string, over: Partial<LiveTarget> = {}): LiveTarget => ({ key, url: 'ws://x', token: async () => 't', refused: () => false, load: async () => ({ Centrifuge: Fake, UnauthorizedError: Error }), ...over })
const last = () => Fake.all.at(-1)!
const look = (state: 'visible' | 'hidden') => {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state })
  document.dispatchEvent(new Event('visibilitychange'))
}
const tick = (ms = 0) => vi.advanceTimersByTimeAsync(ms)

describe('the live connection', () => {
  let heard: LiveMessage[] = []
  onLive((m) => heard.push(m))
  beforeEach(async () => {
    vi.useFakeTimers()
    Fake.all = []
    Fake.alive = true
    heard = []
    look('visible')
    await openLive(null)
  })
  afterEach(async () => { await openLive(null); vi.useRealTimers() })

  it('says what it hears, and after a gap that nothing filled, that everything may be old', async () => {
    await openLive(target('a'))
    expect(liveConnected.value).toBe(false)
    last().up()
    await tick()
    expect(liveConnected.value).toBe(true)
    expect(heard).toEqual([]) // the page has only just read its data
    last().say({ type: 'changed', area: 'features' })
    expect(heard).toEqual([{ type: 'message', data: { type: 'changed', area: 'features' } }])

    last().fire('connecting')
    last().up(true) // nothing was lost
    await tick()
    expect(heard).toHaveLength(1)
    last().fire('connecting')
    last().up(false)
    await tick()
    expect(heard).toEqual([expect.anything(), { type: 'resync' }])
  })

  it('has everything read again after a slow start, too', async () => {
    await openLive(target('slow'))
    await tick(4000)
    last().up()
    await tick()
    expect(heard).toEqual([{ type: 'resync' }])
  })

  it('says that it is away only after a while, and not where it is not set up', async () => {
    await openLive(target('b'))
    last().up()
    last().fire('connecting')
    await tick(9_000)
    expect(liveAway.value).toBe(false)
    await tick(1_500)
    expect(liveAway.value).toBe(true)
    last().up(true)
    expect(liveAway.value).toBe(false)

    await openLive(target('c', { token: async () => { throw new Error('503') }, refused: () => true }))
    await expect(last().options.getToken()).rejects.toThrow()
    last().fire('disconnected')
    await tick(60_000)
    expect(liveAway.value).toBe(false)
    const tries = Fake.all.length
    await tick(300_000) // it may have been a deploy: asked again
    expect(Fake.all.length).toBe(tries + 1)
  })

  it('makes a new connection when the device slept and the old one is dead', async () => {
    await openLive(target('d'))
    last().up()
    look('hidden')
    await tick(30_000)
    look('visible')
    await tick()
    expect(Fake.all).toHaveLength(1) // alive
    Fake.alive = false
    look('hidden')
    await tick(30_000)
    look('visible')
    await tick()
    expect(Fake.all).toHaveLength(2)
    last().up()
    await tick()
    expect(heard).toEqual([{ type: 'resync' }])
  })

  it('keeps one connection per person and workspace; another role is another connection', async () => {
    await openLive(target('e'))
    await openLive(target('e'))
    expect(Fake.all).toHaveLength(1)
    last().up()
    await renewLive()
    expect(Fake.all).toHaveLength(2)
    expect(Fake.all[0]!.open).toBe(false)
    Fake.all[0]!.say({ type: 'changed', area: 'features' }) // the old one has nothing more to say
    expect(heard).toEqual([])
  })

  it('does not go round in circles when a changed role asks for another connection', async () => {
    const renewed = vi.fn(renewLive)
    const page = await mountSuspended(defineComponent(() => { useLive('access', renewed, { poll: 0, catchUp: false }); return () => h('i') }))
    await openLive(target('g'))
    last().up()
    last().say({ type: 'changed', area: 'access' })
    await tick(1000)
    expect(renewed).toHaveBeenCalledTimes(1)
    last().up() // the new one, and what was missed
    await tick(20_000)
    expect(renewed).toHaveBeenCalledTimes(1)
    expect(heard).toContainEqual({ type: 'resync' })
    page.unmount()
  })

  it('reads its area again, only while somebody looks, and polls while the connection is away', async () => {
    const read = vi.fn()
    let on = true
    const page = await mountSuspended(defineComponent(() => { useLive(['features', 'notices'], read, { poll: 30_000, when: () => on }); return () => h('i') }))
    await openLive(target('f'))
    last().up()
    last().say({ type: 'changed', area: 'campaigns' })
    await tick(1000)
    expect(read).not.toHaveBeenCalled()
    last().say({ type: 'changed', area: 'features' })
    await tick(1000)
    expect(read).toHaveBeenCalledTimes(1)
    await tick(120_000)
    expect(read).toHaveBeenCalledTimes(1) // connected: no poll

    look('hidden')
    last().say({ type: 'changed', area: 'notices' })
    await tick(5000)
    expect(read).toHaveBeenCalledTimes(1)
    look('visible')
    await tick(1000)
    expect(read).toHaveBeenCalledTimes(2)

    last().fire('connecting')
    await tick(40_000)
    expect(read).toHaveBeenCalledTimes(3)
    on = false
    await tick(120_000)
    expect(read).toHaveBeenCalledTimes(3)
    on = true
    page.unmount()
    await tick(120_000)
    expect(read).toHaveBeenCalledTimes(3)
  })
})
