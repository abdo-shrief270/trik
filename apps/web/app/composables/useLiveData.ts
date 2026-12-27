import { LIVE_DATA, liveDataName } from '../utils/liveData'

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
    useLive(live.areas, () => refreshNuxtData(keysOf(name)), { gap: live.gap, poll: live.gap && live.gap > 60_000 ? live.gap : 60_000, when: () => keysOf(name).length > 0 })
  }

  // lists that several screens share, once they were asked for
  const session = useSessionStore()
  const loadedFor = (state: string) => () => !!session.workspaceId && useState<string | null>(state, () => null).value === session.workspaceId
  useLive('numbers', () => reloadWhatsAppNumbers(), { when: loadedFor('wa-numbers-ws') })
  useLive('teams', () => reloadTeams(), { when: loadedFor('teams-ws') })
}
