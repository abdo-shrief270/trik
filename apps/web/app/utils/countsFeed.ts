/**
 * When to ask for the counts again. The API keeps an answer for `gap` ms, so an answer is only sure to include an event
 * when it was asked for `gap` after it: ask once soon after the event, and once more when the gap has passed. The first answer
 * of a page may be a kept one too, from before a change that nobody here heard of, so it is asked for once more as well. One
 * request at a time, and never two within the gap, however many events arrive.
 */
export function createCountsFeed(ask: () => Promise<number | null>, opts: { soon?: number; gap?: number; now?: () => number } = {}) {
  const soon = opts.soon ?? 300
  const now = opts.now ?? Date.now
  let gap = opts.gap ?? 5_000
  let timer: ReturnType<typeof setTimeout> | undefined
  let busy = false
  let stopped = false
  let afresh = false
  let askedAt = -Infinity
  let eventAt = -Infinity

  function plan(at: number) {
    clearTimeout(timer)
    timer = setTimeout(run, Math.max(0, at - now()))
  }
  async function run() {
    timer = undefined
    if (busy || stopped) return
    busy = true
    askedAt = now()
    try {
      const next = await ask()
      if (next !== null) gap = Math.max(1_000, next)
    } finally {
      busy = false
      if (stopped) afresh = false
      else if (afresh) {
        afresh = false
        plan(now())
      } else if (askedAt < eventAt + gap) plan(Math.max(askedAt, eventAt) + gap)
    }
  }
  return {
    /** Something the counts depend on changed. */
    poke() {
      eventAt = now()
      if (!busy && timer === undefined && !stopped) plan(Math.max(eventAt + soon, askedAt + gap))
    },
    /** A page that opens, other filters, another workspace: ask at once, whatever was asked for the last one, and once more when a kept answer has run out. */
    restart() {
      askedAt = -Infinity
      eventAt = now()
      if (busy) afresh = true
      else plan(now())
    },
    stop() {
      stopped = true
      clearTimeout(timer)
    },
  }
}
