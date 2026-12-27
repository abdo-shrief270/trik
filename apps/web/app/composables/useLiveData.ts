import { LIVE_DATA, liveDataName } from '../utils/liveData'

/**
 * Reads these keys again, for a screen nobody touched. One that gets no answer (a lost network, a release, too many requests) keeps
 * what it has: Nuxt alone would put the empty default there, or the reader's own "none", and the page would show an error in place of
 * its list, or of a form somebody is typing in. Then it throws, so that useLive tries again. A real refusal (403, 404) shows as ever.
 */
export async function refreshQuietly(keys: string[]): Promise<void> {
  const nuxt = useNuxtApp()
  let missed = false
  const deaf = onUnanswered(() => { missed = true })
  const stops = keys.flatMap((key) => {
    const entry = nuxt._asyncData[key]
    if (!entry || entry.status.value !== 'success') return []
    const had: unknown = entry.data.value
    // in the same instant as Nuxt's own change: nothing on the screen ever sees it
    return [watch(entry.status, (s) => {
      if (!missed || (s !== 'success' && s !== 'error') || entry.data.value === had) return
      const { status } = s === 'error' ? apiProblem(entry.error.value) : { status: 0 }
      if (status !== 0 && status !== 429 && status < 500) return
      nuxt.payload.data[key] = entry.data.value = had
      entry.error.value = undefined
      entry.status.value = 'success'
    }, { flush: 'sync' })]
  })
  try {
    await refreshNuxtData(keys)
  } finally {
    deaf()
    for (const stop of stops) stop()
  }
  if (missed) throw new Error('a live read got no answer')
}

/**
 * Keeps every `useAsyncData` on the screen true (mounted once, in the default layout): when an area changes, the keys that
 * stand on it (LIVE_DATA) are read again. Their data stays in place meanwhile, so nothing flickers.
 */
export function useLiveData() {
  const nuxt = useNuxtApp()
  /** The keys of this entry whose component is on the screen now. */
  const keysOf = (name: string) => Object.entries(nuxt._asyncData).filter(([key, entry]) => entry?._init && liveDataName(key) === name).map(([key]) => key)
  for (const [name, live] of Object.entries(LIVE_DATA)) {
    if (!('areas' in live)) continue
    useLive(live.areas, () => refreshQuietly(keysOf(name)), { gap: live.gap, poll: live.gap && live.gap > 60_000 ? live.gap : 60_000, when: () => keysOf(name).length > 0 })
  }

  // lists that several screens share, once they were asked for
  const session = useSessionStore()
  const loadedFor = (state: string) => () => !!session.workspaceId && useState<string | null>(state, () => null).value === session.workspaceId
  useLive('numbers', () => reloadWhatsAppNumbers(), { when: loadedFor('wa-numbers-ws') })
  useLive('teams', () => reloadTeams(), { when: loadedFor('teams-ws') })
}
