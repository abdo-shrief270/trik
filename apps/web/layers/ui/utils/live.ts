/**
 * When to ask the API again for something that changed: pure timing, no Vue component and no network, shared by the seller app
 * and Trik HQ (the connection itself is composables/useLiveConnection.ts).
 */
import { getCurrentScope, onScopeDispose } from 'vue'

/** "This changed" (App\Support\Realtime\Live): an area's name, never what changed. */
export interface LiveChange {
  type: 'changed'
  area: string
  /** Part of a burst: look (once more) after so many milliseconds, then it is all there. */
  again?: number
  /** Told to everyone at once: each screen asks at its own moment within so many milliseconds. */
  spread?: number
}

const wait = (v: unknown): number | undefined => (typeof v === 'number' && Number.isFinite(v) && v > 0 ? Math.min(v, 30_000) : undefined)

/** Recognises a "this changed" message; null for anything else (never trust a payload's shape). */
export function asChange(data: unknown): LiveChange | null {
  if (!data || typeof data !== 'object') return null
  const d = data as { type?: unknown; area?: unknown; again?: unknown; spread?: unknown }
  if (d.type !== 'changed' || typeof d.area !== 'string') return null
  return { type: 'changed', area: d.area, again: wait(d.again), spread: wait(d.spread) }
}

/** How long to wait before asking, after this message. */
export const changeDelay = (c: Pick<LiveChange, 'again' | 'spread'>, random: () => number = Math.random): number =>
  (c.again ?? 0) + Math.round((c.spread ?? 0) * random())

/**
 * Runs `fn` once, `ms` after the last call: a burst of updates becomes one refetch. A burst that doesn't end (a campaign, an
 * import) doesn't hold it up for ever: it also runs `most` after the first call, again and again until it is quiet.
 */
export function settle(fn: () => unknown, ms = 400, most = Math.max(2_000, ms * 3)): () => void {
  let t: ReturnType<typeof setTimeout> | undefined
  let first: number | null = null
  if (getCurrentScope()) onScopeDispose(() => clearTimeout(t))
  return () => {
    const now = Date.now()
    first ??= now
    clearTimeout(t)
    t = setTimeout(() => {
      first = null
      fn()
    }, Math.max(0, Math.min(now + ms, first + most) - now))
  }
}

/**
 * One reader for something that changes: `poke()` for every hint. The first is answered after `soon` ms; then one request at a
 * time, never two within `gap`, and a gap that grows to `slow` for as long as the hints keep coming. The last hint is never
 * missed: a read that began before it is followed by another, and one that failed (it throws) is tried again after 5 seconds, 10, 20…,
 * TRIES times: nobody may say again that this changed.
 */
const TRIES = 5
export function createLiveFeed(read: () => unknown, opts: { soon?: number; gap?: number; slow?: number; now?: () => number } = {}) {
  const soon = opts.soon ?? 200
  const least = opts.gap ?? 1_000
  const slow = Math.max(least, opts.slow ?? 5_000)
  const now = opts.now ?? Date.now
  let gap = least
  let timer: ReturnType<typeof setTimeout> | undefined
  let busy = false
  let stopped = false
  let failed = 0
  let began = -Infinity
  /** The first and the last moment somebody still waits for (null: nobody). */
  let early: number | null = null
  let late: number | null = null

  function plan() {
    clearTimeout(timer)
    timer = undefined
    if (busy || stopped || early === null) return
    timer = setTimeout(run, Math.max(0, Math.max(early, began + gap) - now()))
  }
  async function run() {
    timer = undefined
    // reading without a pause: a burst; quiet for a while: the next one is answered fast again
    gap = now() - began < gap * 2 ? Math.min(slow, gap * 1.5) : least
    began = now()
    early = late !== null && late > began ? late : null
    if (early === null) late = null
    busy = true
    try {
      await read()
      failed = 0
    } catch {
      // the screen keeps what it has, or says itself what it could not read
      if (++failed <= TRIES) early ??= late = now() + 5_000 * 2 ** (failed - 1)
      else failed = 0
    } finally {
      busy = false
      plan()
    }
  }
  return {
    /** Something changed; `after`: it is complete only so many milliseconds from now. */
    poke(after = 0) {
      if (stopped) return
      const at = now() + Math.max(soon, after)
      early = early === null ? at : Math.min(early, at)
      late = late === null ? at : Math.max(late, at)
      plan()
    },
    stop() {
      stopped = true
      clearTimeout(timer)
    },
  }
}

/** A list's first page read again, over the rows that were there: what "Load more" brought stays where it is, what left goes. */
export function firstPageOver<T extends { id?: string | null }>(have: readonly T[], fresh: readonly T[], more: boolean): T[] {
  if (!more) return [...fresh]
  const seen = new Set(fresh.map((x) => x.id))
  return [...fresh, ...have.slice(fresh.length).filter((x) => !seen.has(x.id))]
}

const reading = new Map<string, Promise<unknown>>()
/** One request for everybody who asks for the same thing at the same moment (a list several components share). */
export function together<T>(key: string, read: () => Promise<T>): Promise<T> {
  const running = reading.get(key)
  if (running) return running as Promise<T>
  const mine = read().finally(() => reading.delete(key))
  reading.set(key, mine)
  return mine
}
