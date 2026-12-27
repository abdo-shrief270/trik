/**
 * Keeps something on the screen true: reads it again when the server says that one of its areas changed, after a gap in the
 * connection, and, while there is no connection, every `poll` milliseconds.
 *
 *   useLive('campaigns', refresh)
 *   useLive(['orders', 'payments'], () => load({ quiet: true }), { poll: 20_000, when: () => allowed.value })
 *
 * `read` must be quiet: what is on the screen stays there while it runs, and a failure changes nothing. A burst is a read every
 * few seconds, one at a time (createLiveFeed). Nothing is read while nobody looks: what was missed is, when they look again.
 * The areas are the API's (config/live.php); a role that can't see one never hears of it.
 */
import { onScopeDispose } from 'vue'

/** After a restart of the server every screen has a gap at once: each part of it catches up at its own moment within this. */
const CATCH_UP_MS = 2_000

export interface LiveOptions {
  /** How often to ask while live updates are away (0: never). */
  poll?: number
  /** Only while this is true (the feature is on, the person may see it, an import is running). */
  when?: () => boolean
  /** Never two reads within so many milliseconds (a heavy report needs longer). */
  gap?: number
  /** False: only for the area itself, not after a gap in the connection either. */
  catchUp?: boolean
}

export function useLive(areas: string | readonly string[], read: () => unknown, opts: LiveOptions = {}): { changed: () => void } {
  const mine = new Set(typeof areas === 'string' ? [areas] : areas)
  const poll = opts.poll ?? 60_000
  const wanted = () => opts.when?.() !== false
  const seen = () => typeof document === 'undefined' || document.visibilityState === 'visible'
  let late = false
  let readAt = Date.now()

  const feed = createLiveFeed(() => {
    if (!wanted()) return
    if (!seen()) {
      late = true
      return
    }
    late = false
    readAt = Date.now()
    return read()
  }, { gap: opts.gap, slow: opts.gap === undefined ? undefined : opts.gap * 3 })

  onLive((m) => {
    if (m.type === 'resync') return opts.catchUp === false ? undefined : feed.poke(changeDelay({ spread: CATCH_UP_MS }))
    const change = asChange(m.data)
    if (change && mine.has(change.area)) feed.poke(changeDelay(change))
  })

  if (typeof document !== 'undefined') {
    const back = () => {
      if (seen() && (late || (poll > 0 && !liveConnected.value && Date.now() - readAt > poll / 2))) feed.poke()
    }
    document.addEventListener('visibilitychange', back)
    const timer = poll > 0
      ? setInterval(() => { if (!liveConnected.value && seen() && wanted() && Date.now() - readAt >= poll) feed.poke() }, Math.min(poll, 5_000))
      : undefined
    onScopeDispose(() => {
      document.removeEventListener('visibilitychange', back)
      clearInterval(timer)
    })
  }
  onScopeDispose(() => feed.stop())
  /** Something was just done here that changes it. */
  return { changed: () => feed.poke() }
}
