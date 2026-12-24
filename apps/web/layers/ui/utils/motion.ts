/**
 * The motion vocabulary's pure logic (tested in tests/unit/motion.spec.ts). Four durations, one easing; only
 * transform and opacity move (and the SVG stroke of a tick). See docs/frontend/ui-foundation.md, "Motion".
 */

/** Milliseconds: fast (hover, press, fades), base (panels, messages, the page), glide (rows, numbers), draw (ticks, charts). */
export const MOTION = { fast: 120, base: 200, glide: 240, draw: 400 } as const

/** ease-out-expo, cubic-bezier(0.16, 1, 0.3, 1): things arrive quickly and settle; nothing bounces. */
export function easeOutExpo(t: number): number {
  if (t <= 0) return 0
  return t >= 1 ? 1 : 1 - 2 ** (-10 * t)
}

/** The number to show `progress` (0…1) of the way through a count-up: whole numbers only, never past the target. */
export function countUpValue(from: number, to: number, progress: number): number {
  const v = from + (to - from) * easeOutExpo(progress)
  return to >= from ? Math.min(to, Math.round(v)) : Math.max(to, Math.round(v))
}

/** At most this many rows of a list move at once; a bigger change swaps in place, and in a longer list nothing glides (no layout animation on long lists). */
export const MAX_MOVING_ROWS = 12

/** Should a list change animate? Not with reduced motion, not while the pointer is over the list, and not when more than `max` rows changed. */
export function listShouldAnimate(changed: number, options: { reduced?: boolean; hovering?: boolean; max?: number } = {}): boolean {
  if (options.reduced || options.hovering) return false
  return changed > 0 && changed <= (options.max ?? MAX_MOVING_ROWS)
}

/** How many keys were added, removed or moved between two orders of a list. */
export function changedRows(before: readonly string[], after: readonly string[]): number {
  const was = new Map(before.map((k, i) => [k, i]))
  const now = new Set(after)
  const gone = before.filter((k) => !now.has(k)).length
  const kept = after.filter((k) => was.has(k))
  const came = after.length - kept.length
  // rows that kept their relative order did not move (they only glide to make room)
  let moved = 0
  let last = -1
  for (const k of kept) {
    const at = was.get(k)!
    if (at < last) moved++
    else last = at
  }
  return gone + came + moved
}

/**
 * A card's tilt toward the pointer, in degrees: `x` tips it back or forward, `y` turns it. At most `max` degrees at
 * the card's edge, 0 at its centre. The pointer position is in viewport coordinates, like the rectangle.
 */
export function tiltAngles(pointer: { x: number; y: number }, rect: { left: number; top: number; width: number; height: number }, max = 4): { x: number; y: number } {
  if (rect.width <= 0 || rect.height <= 0) return { x: 0, y: 0 }
  const clamp = (n: number) => Math.max(-1, Math.min(1, n))
  const dx = clamp(((pointer.x - rect.left) / rect.width) * 2 - 1)
  const dy = clamp(((pointer.y - rect.top) / rect.height) * 2 - 1)
  const round = (n: number) => Math.round(n * 100) / 100 + 0 // + 0: never -0
  return { x: round(-dy * max), y: round(dx * max) }
}

/**
 * The confirm signature (M6), from the press: the first two ticks draw, the third draws slower, the chip floods
 * lime, a hold long enough to read "Trik'd" and to press Undo, then the row collapses. Under 700 ms to the lime chip.
 */
export const CONFIRM_TIMELINE = { ticks: 80, third: 240, lime: 400, settled: 600, collapse: 1400, done: 1640 } as const
export type ConfirmPhase = 'idle' | 'drawing' | 'held' | 'leaving' | 'done'

/** The phase `elapsed` ms after the press. With reduced motion the chip reads Trik'd at once and nothing is drawn. */
export function confirmPhase(elapsed: number | null, reduced = false): ConfirmPhase {
  if (elapsed === null) return 'idle'
  if (reduced) return elapsed < CONFIRM_TIMELINE.collapse ? 'held' : 'done'
  if (elapsed < CONFIRM_TIMELINE.settled) return 'drawing'
  if (elapsed < CONFIRM_TIMELINE.collapse) return 'held'
  return elapsed < CONFIRM_TIMELINE.done ? 'leaving' : 'done'
}

/** Bulk confirm: rows collapse top to bottom 40 ms apart, capped at 8; the rest leave at once. Delay in ms for row `index`. */
export function bulkCollapseDelay(index: number): number {
  return index < 8 ? index * 40 : 0
}

/** Is the 3D drawing allowed here? Not with reduced motion, Save-Data, no WebGL, a small or weak device, or below 40 px. */
export function allow3D(env: { reduced: boolean; saveData: boolean; webgl: boolean; deviceMemory?: number; cores?: number; size: number }): boolean {
  if (env.reduced || env.saveData || !env.webgl) return false
  if (env.size < 40) return false
  if (env.deviceMemory !== undefined && env.deviceMemory < 4) return false
  if (env.cores !== undefined && env.cores < 4) return false
  return true
}
