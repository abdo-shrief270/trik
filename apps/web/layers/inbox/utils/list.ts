/**
 * Pure helpers for the conversation list: which rows of a long list are drawn, and what stays where it is while the
 * pointer is on the list. Tested in tests/unit/inboxList.spec.ts.
 */

/** Lists up to this long draw every row (and may glide); longer ones draw only the rows near the viewport. */
export const WINDOW_FROM = 60

export interface WindowRange { start: number; end: number; before: number; after: number }

/**
 * The rows of a list of equal-height rows to draw for a scroll position: `[start, end)`, with the height of the
 * rows left out above and below (the spacers that keep the scrollbar true). `overscan` rows are drawn past each edge
 * so a fast scroll and the keyboard never meet a blank.
 */
export function windowRange(scrollTop: number, viewport: number, rowHeight: number, count: number, overscan = 6): WindowRange {
  if (count <= 0 || rowHeight <= 0) return { start: 0, end: 0, before: 0, after: 0 }
  const first = Math.max(0, Math.floor(Math.max(0, scrollTop) / rowHeight) - overscan)
  const visible = Math.ceil(Math.max(viewport, rowHeight) / rowHeight) + overscan * 2
  const start = Math.min(first, Math.max(0, count - 1))
  const end = Math.min(count, start + visible)
  return { start, end, before: start * rowHeight, after: (count - end) * rowHeight }
}

/** The scroll position that brings row `index` into view (unchanged when it already is). */
export function scrollToRow(index: number, scrollTop: number, viewport: number, rowHeight: number): number {
  const top = index * rowHeight
  if (top < scrollTop) return top
  if (top + rowHeight > scrollTop + viewport) return top + rowHeight - viewport
  return scrollTop
}

/**
 * The rows to show while the list is held still (the pointer is on it): the rows that were there, in the order they
 * were in, with their newest data. Rows that arrived above or between them wait (`waiting`); rows that arrived after
 * the last of them (an older page that was just loaded) are added at the end, where nothing moves. Rows that left
 * stay as they were until the hold ends. Nothing under the pointer moves.
 */
export function heldRows<T extends { id?: string }>(held: readonly T[], fresh: readonly T[]): { rows: T[]; waiting: number } {
  const byId = new Map(fresh.map((r) => [r.id, r]))
  const known = new Set(held.map((r) => r.id))
  let last = -1
  fresh.forEach((r, i) => { if (known.has(r.id)) last = i })
  const tail = held.length ? fresh.slice(last + 1).filter((r) => !known.has(r.id)) : []
  const waiting = fresh.filter((r, i) => !known.has(r.id) && (i <= last || !held.length)).length
  return { rows: [...held.map((r) => byId.get(r.id) ?? r), ...tail], waiting }
}
