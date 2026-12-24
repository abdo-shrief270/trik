import type { ChipTone } from '../../ui/utils/kit'
import type { IconName } from '../../ui/utils/icons'

/** One chip of a conversation row. `kind` draws the ones that are not a plain UiChip. */
export interface RowChip {
  id: string
  label: string
  tone?: ChipTone
  icon?: IconName
  kind?: 'number' | 'tag' | 'due' | 'order'
}

/** Space between two chips, and what "+12" needs at the end of the line (px). */
export const CHIP_GAP = 4
export const CHIP_MORE = 24

/**
 * How many of the chips fit whole on one line, in order: when not all of them do, "+n" takes the end of the line.
 * The first one always shows (it is cut with "…" when it alone is too long).
 */
export function chipsThatFit(widths: readonly number[], line: number, more = CHIP_MORE, gap = CHIP_GAP): number {
  if (line <= 0) return widths.length // not laid out yet
  const total = widths.reduce((sum, w) => sum + w, 0) + Math.max(0, widths.length - 1) * gap
  if (total <= line) return widths.length
  let used = 0
  let n = 0
  for (const w of widths) {
    const next = used + (n ? gap : 0) + w
    if (next + gap + more > line) break
    used = next
    n++
  }
  return Math.max(1, n)
}
