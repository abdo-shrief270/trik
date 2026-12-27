import { describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import { defineComponent, h, ref } from 'vue'
import { useLiveCounts } from '../../app/composables/useLiveCounts'

mockNuxtImport('useSessionStore', () => () => ({ workspaceId: 'w1' }))

type Ask = { resolve: (n: number) => void; reject: (e: unknown) => void }
const pause = () => new Promise((r) => setTimeout(r, 5))

describe('the numbers beside filters', () => {
  it('stay through a failure, but never under other filters, and a late answer of the filter before is dropped', async () => {
    const asked: Ask[] = []
    const key = ref<string | null>('all')
    const ask = vi.fn(() => new Promise<number>((resolve, reject) => asked.push({ resolve, reject })))
    let counts!: ReturnType<typeof useLiveCounts<number>>
    const w = await mountSuspended(defineComponent({ setup() { counts = useLiveCounts({ key: () => key.value, ask, areas: ['orders'], gap: 1000 }); return () => h('div') } }))
    await pause()
    asked.shift()!.resolve(7)
    await pause()
    expect(counts.data.value).toBe(7)
    expect(counts.current.value).toBe(true)

    key.value = 'loss'
    await pause()
    expect(counts.current.value).toBe(false) // still on screen, but of the filter before
    key.value = 'cod' // one request at a time: the next one waits for this one, whose answer is for nobody
    await pause()
    expect(asked).toHaveLength(1)
    asked.shift()!.resolve(1)
    await pause()
    expect(counts.data.value).toBe(7)
    asked.shift()!.reject(new Error('offline'))
    await pause()
    expect(counts.data.value).toBeNull()

    key.value = null // the feature was turned off
    await pause()
    expect(asked).toHaveLength(0)
    w.unmount()
  })
})
