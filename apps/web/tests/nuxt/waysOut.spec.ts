import { describe, expect, it, vi } from 'vitest'
import { effectScope, ref } from 'vue'
import { useWaysOut } from '../../app/composables/useWaysOut'

const pause = () => new Promise((r) => setTimeout(r, 5))
const applied = ['a', 'b', 'c', 'd'].map((id) => ({ id, label: id }))

describe('what comes back to an empty list without each of its filters', () => {
  it('asks about three at most, one after the other, and once for the same list', async () => {
    const key = ref<string | null>('one')
    const fresh = ref(0)
    const ask = vi.fn(async (id: string) => ({ n: id === 'd' ? 0 : 2, words: id }))
    const scope = effectScope()
    const leaves = scope.run(() => useWaysOut({ key: () => key.value, applied: () => applied, ask, fresh: () => fresh.value }))!
    await pause()
    expect(ask.mock.calls.map(([id]) => id)).toEqual(['d', 'c', 'b'])
    expect(leaves.value).toEqual({ d: { n: 0, words: 'd' }, c: { n: 2, words: 'c' }, b: { n: 2, words: 'b' } })
    fresh.value++ // something moved, a moment later
    key.value = null // read again
    await pause()
    key.value = 'one'
    await pause()
    expect(ask).toHaveBeenCalledTimes(3)
    scope.stop()
  })

  it('a list that loads again while it asks gets its answers all the same; one that filled asks no more', async () => {
    const key = ref<string | null>('one')
    const waiting: (() => void)[] = []
    const ask = vi.fn((id: string) => new Promise<{ n: number; words: string }>((done) => waiting.push(() => done({ n: 1, words: id }))))
    const scope = effectScope()
    const leaves = scope.run(() => useWaysOut({ key: () => key.value, applied: () => applied, ask }))!
    await pause()
    key.value = null
    await pause()
    key.value = 'one' // empty again, before the first answer is here
    await pause()
    expect(ask).toHaveBeenCalledTimes(2)
    waiting.shift()!() // the late answer goes on with nothing
    await pause()
    expect(ask).toHaveBeenCalledTimes(2)
    for (let i = 0; i < 3; i++) { waiting.shift()!(); await pause() }
    expect(Object.keys(leaves.value)).toEqual(['d', 'c', 'b'])

    key.value = 'two'
    await pause()
    key.value = null
    waiting.shift()!()
    await pause()
    expect(ask).toHaveBeenCalledTimes(5) // the first of "two", and not its others
    scope.stop()
  })
})
