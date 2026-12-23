import type { components } from '~/types/api'
import { createCountsFeed } from '../utils/orders'

export type InboxCounts = components['schemas']['InboxCounts']

/**
 * The numbers of the inbox's side panel (GET /inbox/counts): one answer shared by the panel, the filters and the phone's
 * chips. It has no event of its own: it is asked for again on the events that move conversations and orders, once
 * more when the API's short-lived answer has expired (`meta.refresh_after`), and never twice at the same time. Null
 * until the first answer, or when this person or workspace has none.
 */
const FALLBACK_MS = 30_000
const MOVES = new Set(['conversation.updated', 'conversation.snooze_ended', 'order.updated', 'badges.updated', 'resync'])
let users = 0
let stopFeed: (() => void) | null = null
let feed: ReturnType<typeof createCountsFeed> | null = null

export function useInboxCounts() {
  const counts = useState<InboxCounts | null>('inbox-counts', () => null)
  const session = useSessionStore()
  let late = false

  async function ask(): Promise<number | null> {
    const workspace = session.workspaceId
    if (!workspace) return null
    if (document.visibilityState !== 'visible') {
      late = true // asked for when someone looks again
      return null
    }
    try {
      const res = await call(useApi().GET('/inbox/counts', { params: inWorkspace() }))
      if (session.workspaceId === workspace) counts.value = res.data
      return res.meta.refresh_after * 1000
    } catch (e) {
      // off here, or not allowed: no numbers. Anything else keeps the last ones; the next event asks again.
      if (session.workspaceId === workspace && e instanceof ApiError && (e.status === 403 || e.status === 404)) counts.value = null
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
          counts.value = null
          mine.restart()
        }, { immediate: true })
        const seen = () => {
          if (document.visibilityState !== 'visible' || !late) return
          late = false
          mine.poke()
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

  /** Something was just done here (a chat closed, taken): the numbers follow without waiting for its event. */
  return { counts, changed: () => feed?.poke() }
}
