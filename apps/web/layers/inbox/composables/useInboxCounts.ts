import type { components } from '~/types/api'
import type { ViewFilters } from '../utils/tools'

export type InboxCounts = components['schemas']['InboxCounts']

/**
 * The numbers of the inbox's side panel (GET /inbox/counts): one answer shared by the panel, the filters and the phone's
 * chips. It is asked for under the list's own filters (`follow()`): the queues stay whole, the numbers beside the filters and the
 * list's size (`size`) follow them. While another set of filters is on its way the last numbers stay; the size doesn't, and
 * after a failure neither do: they would be another list's. It has no event of its own: it is asked for again on the events that move conversations and orders, once
 * more when the API's short-lived answer has expired (`meta.refresh_after`), and never twice at the same time. Null
 * until the first answer, or when this person or workspace has none.
 */
const FALLBACK_MS = 30_000
/** With a search each answer is one of the 30 a person may ask for in a minute. */
const SEARCH_GAP_MS = 30_000
const MOVES = new Set(['conversation.updated', 'conversation.snooze_ended', 'order.updated', 'badges.updated', 'resync'])
let users = 0
let stopFeed: (() => void) | null = null
let feed: ReturnType<typeof createCountsFeed> | null = null

export function useInboxCounts() {
  const counts = useState<InboxCounts | null>('inbox-counts', () => null)
  const wanted = useState<string>('inbox-counts-for', () => '{}')
  const holds = useState<string | null>('inbox-counts-of', () => null)
  const session = useSessionStore()
  let late = false

  async function ask(): Promise<number | null> {
    const workspace = session.workspaceId
    if (!workspace) return null
    if (document.visibilityState !== 'visible') {
      late = true // asked for when someone looks again
      return null
    }
    const asked = wanted.value
    const filters = JSON.parse(asked) as ViewFilters
    try {
      const res = await call(useApi().GET('/inbox/counts', { params: { ...inWorkspace(), query: filters } }))
      if (session.workspaceId === workspace && wanted.value === asked) {
        counts.value = res.data
        holds.value = asked
      }
      return filters.q ? SEARCH_GAP_MS : res.meta.refresh_after * 1000
    } catch (e) {
      if (session.workspaceId !== workspace || wanted.value !== asked) return null
      // off here, or not allowed: no numbers. Anything else keeps the queues' (but not another list's beside the filters); the next event asks again.
      if (e instanceof ApiError && (e.status === 403 || e.status === 404) && e.code !== 'orders-not-visible') counts.value = null
      if (holds.value !== asked) holds.value = null
      return null
    }
  }

  if (import.meta.client) {
    if (users++ === 0) {
      const scope = effectScope(true)
      feed = createCountsFeed(ask)
      const mine = feed
      scope.run(() => {
        onRealtime((e) => MOVES.has(e.type) && mine.poke())
        watch(() => session.workspaceId, () => {
          counts.value = holds.value = null
          mine.restart()
        }, { immediate: true })
        watch(wanted, () => mine.restart())
        const seen = () => {
          if (document.visibilityState !== 'visible' || !late) return
          late = false
          mine.restart() // at once: a turn that passed while nobody looked asked nothing
        }
        document.addEventListener('visibilitychange', seen)
        // no live updates here (not configured, or reconnecting): a slow poll instead
        const poll = setInterval(() => !realtimeConnected.value && mine.poke(), FALLBACK_MS)
        onScopeDispose(() => {
          document.removeEventListener('visibilitychange', seen)
          clearInterval(poll)
        })
      })
      stopFeed = () => {
        mine.stop()
        scope.stop()
      }
    }
    onScopeDispose(() => {
      if (--users > 0) return
      stopFeed?.()
      stopFeed = null
      feed = null
    })
  }

  /** What the list shows now. */
  const follow = (filters: ViewFilters) => { wanted.value = JSON.stringify(filters) }
  /** The numbers beside the filters. */
  const facets = computed(() => (holds.value === null ? null : counts.value))
  /** How many conversations the list has with the filters that are on now; `more`: at least so many. */
  const size = computed(() => (counts.value && holds.value === wanted.value ? { n: counts.value.total, more: counts.value.partial } : null))
  /** How many conversations a list with these filters would have, asked once (an empty list's ways out). */
  async function countWith(filters: ViewFilters) {
    const { data } = await call(useApi().GET('/inbox/counts', { params: { ...inWorkspace(), query: filters } }))
    return { n: data.total, more: data.partial }
  }
  /** Something was just done here (a chat closed, taken): the numbers follow without waiting for its event. */
  return { counts, facets, size, follow, countWith, changed: () => feed?.poke() }
}
