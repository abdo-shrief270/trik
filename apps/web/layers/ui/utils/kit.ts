/**
 * Pure logic behind the kit's components (tested in tests/unit/kit.spec.ts). No Vue, no DOM: components pass in
 * what they measured and render what comes back.
 */

export type Tone = 'neutral' | 'info' | 'success' | 'warning' | 'danger'

/** Text + background classes for a tone on a light surface (alerts, stat deltas, chips). Lime is never here. */
export const TONE_SOFT: Record<Tone, string> = {
  neutral: 'bg-surface-sunken text-ink',
  info: 'bg-info-bg text-info',
  success: 'bg-success-bg text-success',
  warning: 'bg-warning-bg text-warning',
  danger: 'bg-danger-bg text-danger',
}

/** Text-only tone classes. */
export const TONE_TEXT: Record<Tone, string> = {
  neutral: 'text-muted',
  info: 'text-info',
  success: 'text-success',
  warning: 'text-warning',
  danger: 'text-danger',
}

/**
 * Roving focus for tabs, segmented controls and menus: the index to move to for a key, or -1 when the key is not
 * ours. Horizontal arrows are mirrored in RTL (ArrowLeft goes to the *next* item); Home/End jump; ends wrap.
 * `enabled` lists the indexes that can take focus (omit when all can).
 */
export function rovingIndex(
  key: string,
  current: number,
  count: number,
  options: { rtl?: boolean; orientation?: 'horizontal' | 'vertical'; enabled?: number[] } = {},
): number {
  const order = options.enabled ?? Array.from({ length: count }, (_, i) => i)
  if (order.length === 0) return -1
  const horizontal = (options.orientation ?? 'horizontal') === 'horizontal'
  const next = horizontal ? (options.rtl ? 'ArrowLeft' : 'ArrowRight') : 'ArrowDown'
  const prev = horizontal ? (options.rtl ? 'ArrowRight' : 'ArrowLeft') : 'ArrowUp'
  if (key === 'Home') return order[0]!
  if (key === 'End') return order[order.length - 1]!
  if (key !== next && key !== prev) return -1
  const at = order.indexOf(current)
  if (at === -1) return key === next ? order[0]! : order[order.length - 1]!
  return order[(at + (key === next ? 1 : -1) + order.length) % order.length]!
}

/** The header checkbox of a table: nothing, some or every visible row selected. */
export function selectionState(selected: readonly string[], ids: readonly string[]): 'none' | 'some' | 'all' {
  if (ids.length === 0) return 'none'
  const chosen = new Set(selected)
  const hits = ids.filter((id) => chosen.has(id)).length
  return hits === 0 ? 'none' : hits === ids.length ? 'all' : 'some'
}

/** Click on the header checkbox: select every visible row, or clear them when all are already selected. Rows that are selected but not visible (another page) stay. */
export function toggleAll(selected: readonly string[], ids: readonly string[]): string[] {
  const visible = new Set(ids)
  const others = selected.filter((id) => !visible.has(id))
  return selectionState(selected, ids) === 'all' ? others : [...others, ...ids]
}

/** Click on a row checkbox. */
export function toggleOne(selected: readonly string[], id: string): string[] {
  return selected.includes(id) ? selected.filter((s) => s !== id) : [...selected, id]
}

/**
 * UiTable's stack mode: are the rows cards right now? With `stackBelow` (px) the table's own measured width decides
 * (until it is measured, the window does); without it, the window being below `md` does.
 */
export function isStacked(stackBelow: number | undefined, width: number | null, narrowWindow: boolean): boolean {
  if (stackBelow === undefined || width === null) return narrowWindow
  return width < stackBelow
}

export interface Rect { top: number; left: number; width: number; height: number }
export interface Placed { top: number; left: number; side: 'top' | 'bottom' }

/**
 * Where a tooltip or help popover goes (fixed coordinates): centred on its trigger, on the wanted side unless it
 * would leave the viewport, then nudged sideways to stay `margin` px inside. Works the same in RTL and LTR.
 */
export function placePopover(
  trigger: Rect,
  size: { width: number; height: number },
  viewport: { width: number; height: number },
  side: 'top' | 'bottom' = 'top',
  gap = 8,
  margin = 8,
): Placed {
  const fitsTop = trigger.top - gap - size.height >= margin
  const fitsBottom = trigger.top + trigger.height + gap + size.height <= viewport.height - margin
  const chosen = side === 'top' ? (fitsTop || !fitsBottom ? 'top' : 'bottom') : fitsBottom || !fitsTop ? 'bottom' : 'top'
  const top = chosen === 'top' ? trigger.top - gap - size.height : trigger.top + trigger.height + gap
  const centred = trigger.left + trigger.width / 2 - size.width / 2
  const left = Math.max(margin, Math.min(centred, viewport.width - margin - size.width))
  return { top: Math.round(Math.max(margin, top)), left: Math.round(left), side: chosen }
}

/**
 * Which edges of a horizontally scrolling strip have more content (physical left / right), from the element's
 * scroll metrics. In RTL `scrollLeft` runs from 0 down to a negative number; the maths is the same on its absolute value.
 */
export function overflowEdges(scrollLeft: number, scrollWidth: number, clientWidth: number, rtl: boolean): { left: boolean; right: boolean } {
  const max = scrollWidth - clientWidth
  if (max <= 1) return { left: false, right: false }
  const fromStart = Math.min(Math.abs(scrollLeft), max)
  const atStart = fromStart <= 1
  const atEnd = fromStart >= max - 1
  return rtl ? { left: !atEnd, right: !atStart } : { left: !atStart, right: !atEnd }
}

export interface ChecklistStep { id: string; state: 'todo' | 'pending' | 'done' | 'blocked' }

/** Progress of a setup checklist: how many are done and which step to highlight (the first one still to do). */
export function checklistProgress(steps: readonly ChecklistStep[]): { done: number; total: number; nextId: string | null; complete: boolean } {
  const done = steps.filter((s) => s.state === 'done').length
  const next = steps.find((s) => s.state === 'todo') ?? steps.find((s) => s.state === 'blocked') ?? null
  return { done, total: steps.length, nextId: next?.id ?? null, complete: steps.length > 0 && done === steps.length }
}

/** A delta's tone: is going up good news? `sign` is the direction of the change (0: no change). */
export function deltaTone(sign: number, upIsGood = true): Tone {
  if (sign === 0 || Number.isNaN(sign)) return 'neutral'
  return sign > 0 === upIsGood ? 'success' : 'danger'
}

/** The id fragment for `aria-describedby` from optional parts (error first, so it is read first). */
export function describedBy(...ids: (string | false | null | undefined)[]): string | undefined {
  return ids.filter(Boolean).join(' ') || undefined
}

/** Add `id` to a space-separated id list (an existing `aria-describedby`), keeping what is there and never twice. */
export function addIdRef(list: string | null | undefined, id: string): string {
  const ids = (list ?? '').split(/\s+/).filter(Boolean)
  return ids.includes(id) ? ids.join(' ') : [...ids, id].join(' ')
}

/** Take `id` out of a space-separated id list; `undefined` when nothing is left (drop the attribute). */
export function removeIdRef(list: string | null | undefined, id: string): string | undefined {
  return (list ?? '').split(/\s+/).filter((x) => x && x !== id).join(' ') || undefined
}

/** What a keyboard can reach: UiTooltip looks for this inside its slot, and makes its target focusable when there is none. */
export const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'

/** DOM ids of a tab and its panel: `base` is the UiTabs `id` prop, so two tab sets on one page never share an id. */
export const tabDomId = (base: string, tab: string): string => `${base}-tab-${tab}`
export const tabPanelId = (base: string, tab: string): string => `${base}-panel-${tab}`

/** The selected tab of in-page tabs: the model when it names a tab, else the first one (so one tab is always tabbable). */
export function selectedTab(tabs: readonly { id: string }[], model: string | undefined): string | undefined {
  return tabs.some((t) => t.id === model) ? model : tabs[0]?.id
}

/** Contrast ratio of two #RRGGBB colours (WCAG 2): the tokens test keeps control borders at 3:1 or more. */
export function contrastRatio(a: string, b: string): number {
  const lum = (hex: string) => {
    const n = hex.replace('#', '')
    const [r, g, bl] = [0, 2, 4].map((i) => {
      const c = parseInt(n.slice(i, i + 2), 16) / 255
      return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
    }) as [number, number, number]
    return 0.2126 * r + 0.7152 * g + 0.0722 * bl
  }
  const [hi, lo] = [lum(a), lum(b)].sort((x, y) => y - x) as [number, number]
  return (hi + 0.05) / (lo + 0.05)
}
