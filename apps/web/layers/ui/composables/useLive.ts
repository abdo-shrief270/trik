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
  /** Also while connected, for what the server measures or finds only when it is asked and so never tells: this many milliseconds after the last read. */
  every?: number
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
  const every = opts.every ?? 0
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
    /** By the clock: how old what is on the screen may get, without a connection and with one (0: any age). */
    const age = () => (liveConnected.value ? every : poll > 0 && every > 0 ? Math.min(poll, every) : poll || every)
    const back = () => {
      if (seen() && (late || (age() > 0 && Date.now() - readAt > age() / 2))) feed.poke()
    }
    document.addEventListener('visibilitychange', back)
    const steps = [poll, every, 5_000].filter((ms) => ms > 0)
    const timer = steps.length > 1
      ? setInterval(() => { if (age() > 0 && seen() && wanted() && Date.now() - readAt >= age()) feed.poke() }, Math.min(...steps))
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
