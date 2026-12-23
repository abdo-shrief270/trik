import type { RealtimeEvent } from '~/utils/realtime'

/**
 * Numbers beside filters (an orders list's counts, the board's summary): asked for when `key` changes, and again after the live
 * events that move them, one request at a time and never two within `gap` ms (as long as the API keeps an answer).
 *
 *   const { data: counts } = useLiveCounts({ key: () => JSON.stringify(query.value), ask: async () => (await call(…)).data, events: ['order.updated'], gap: 10_000 })
 *
 * `key` null: not asked for (no permission, the feature is off). The last numbers stay on screen while the next ones are
 * on their way, except in another workspace. They are a courtesy: a failure keeps what was there, silently,
 * but never under other filters (the numbers of the filters before these would not be true).
 */
export function useLiveCounts<T>(opts: { key: () => string | null; ask: () => Promise<T | null | undefined>; events: RealtimeEvent['type'][]; gap?: number }) {
  const session = useSessionStore()
  const data = ref<T | null>(null) as Ref<T | null>
  let late = false
  let holds: string | null = null // what the numbers on screen were asked for
  const at = () => `${session.workspaceId}:${opts.key()}`

  const feed = createCountsFeed(async () => {
    const asked = at()
    if (opts.key() === null || !session.workspaceId) return null
    if (document.visibilityState !== 'visible') {
      late = true // when someone looks again
      return null
    }
    try {
      const answer = await opts.ask()
      if (at() === asked) {
        data.value = answer ?? null
        holds = asked
      }
    } catch (e) {
      if (at() === asked && (holds !== asked || (e instanceof ApiError && (e.status === 403 || e.status === 404)))) data.value = null
    }
    return null
  }, { gap: opts.gap ?? 10_000 })

  watch(() => session.workspaceId, () => (data.value = null))
  watch(at, () => {
    if (opts.key() === null) data.value = null
    else feed.restart()
  }, { immediate: true })
  onRealtime((e) => (opts.events.includes(e.type) || e.type === 'resync') && feed.poke())
  const seen = () => {
    if (document.visibilityState !== 'visible' || !late) return
    late = false
    feed.restart()
  }
  document.addEventListener('visibilitychange', seen)
  onScopeDispose(() => {
    document.removeEventListener('visibilitychange', seen)
    feed.stop()
  })
  /** Something was just done here that moves them. */
  return { data, changed: () => feed.poke() }
}
