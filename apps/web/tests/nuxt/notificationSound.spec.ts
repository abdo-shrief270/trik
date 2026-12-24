import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import { defineComponent, h } from 'vue'
import { useNotificationSound } from '../../app/composables/useNotificationSound'

let heard: (e: object) => void = () => {}
mockNuxtImport('onRealtime', () => (handler: (e: object) => void) => { heard = handler })

describe('the sound of a notification', () => {
  const play = vi.fn(async () => {})
  let pressed = true
  beforeEach(async () => {
    localStorage.clear()
    play.mockClear()
    pressed = true
    vi.stubGlobal('Audio', class { currentTime = 0; play = play })
    Object.defineProperty(navigator, 'userActivation', { configurable: true, value: { get hasBeenActive() { return pressed } } })
    vi.useFakeTimers({ toFake: ['Date'] })
    await mountSuspended(defineComponent(() => { useNotificationSound(); return () => h('div') }))
  })
  afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })
  const news = (id: string, sound: boolean | undefined = true) => heard({ type: 'notification.created', id, sound })

  it('plays only what this person asked to hear, once whatever the number of tabs, and a burst as one', () => {
    news('a', false)
    heard({ type: 'notification.read' })
    expect(play).not.toHaveBeenCalled()
    news('b')
    news('b') // another tab
    news('c') // right behind it
    expect(play).toHaveBeenCalledTimes(1)
    vi.setSystemTime(Date.now() + 5000)
    news('d')
    expect(play).toHaveBeenCalledTimes(2)
  })

  it('is silent until the person has used the page', () => {
    pressed = false
    news('a')
    expect(play).not.toHaveBeenCalled()
  })
})
