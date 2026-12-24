/**
 * Pure logic of the command bar (M5; tested in tests/unit/command.spec.ts): what the box's text means, which
 * commands it keeps, in which groups and order.
 */
import type { RouteLocationRaw } from 'vue-router'
import type { IconName } from './icons'
import type { ChipTone } from './kit'
import { normalizeSearch } from './select'

export interface CommandItem {
  id: string
  /** `page`: a place to jump to. `action`: something to do (listed after typing `>`, and under "Actions"). `result`: something found by search. */
  kind: 'page' | 'action' | 'result'
  /** The group's heading, already translated ("Jump to", "Customers", "On order #1052"). Items of one group stay together. */
  group: string
  label: string
  /** Muted, after the label: "23 waiting", "settings", a phone number. */
  hint?: string
  icon?: IconName
  /** Where it goes. A command has `to` or `run` (or both: `run` first). */
  to?: RouteLocationRaw
  run?: () => unknown
  /** The shortcut that does the same thing, as key caps: ['G', 'C']. */
  keys?: string[]
  /** A status at the end of the row. */
  chip?: { tone: ChipTone; label: string }
  /** Other words that find it ("billing" for Plans, the Arabic name of an English page). */
  keywords?: string[]
  /** `orders` / `people`: also listed when the box starts with `#` / `@`. */
  scope?: 'orders' | 'people'
  /** A dangerous action (cancel, delete, block): it never runs on Enter alone; `run` must open its confirm dialog. */
  danger?: boolean
}

export type CommandMode = 'all' | 'actions' | 'orders' | 'people'
export interface CommandQuery { mode: CommandMode; text: string }

/** `> conf` lists actions, `# 1048` orders, `@ mona` people; anything else searches everything. */
export function parseCommandQuery(raw: string): CommandQuery {
  const q = raw.replace(/^\s+/, '')
  const mode = q[0] === '>' ? 'actions' : q[0] === '#' ? 'orders' : q[0] === '@' ? 'people' : 'all'
  return { mode, text: (mode === 'all' ? q : q.slice(1)).trim() }
}

/** Digits (an order number, the end of a phone number): the caller's search goes straight there. */
export function isNumberQuery(text: string): boolean {
  return /^[\d\s+#-]{2,}$/.test(normalizeSearch(text)) && /\d/.test(text)
}

/** How well a command matches: 3 the label starts with the text, 2 a word of it does, 1 it or a keyword contains it, 0 no match. */
export function commandScore(item: Pick<CommandItem, 'label' | 'keywords' | 'hint'>, text: string): number {
  const q = normalizeSearch(text)
  if (!q) return 1
  const label = normalizeSearch(item.label)
  if (label.startsWith(q)) return 3
  if (label.split(' ').some((w) => w.startsWith(q))) return 2
  if (label.includes(q)) return 1
  return (item.keywords ?? []).some((k) => normalizeSearch(k).includes(q)) ? 1 : 0
}

export interface CommandGroup { title: string; items: CommandItem[] }

/**
 * The rows to show, grouped: the commands the query keeps (in the mode's scope), best match first inside each
 * group, at most `perGroup` per group while searching (everything when the box is empty), then the search results
 * in the groups they came in. Groups keep the order they first appear in.
 */
export function commandGroups(items: readonly CommandItem[], query: CommandQuery, found: readonly CommandItem[] = [], perGroup = 3): CommandGroup[] {
  const inScope = (i: CommandItem) =>
    query.mode === 'all' ? (query.text ? true : i.kind !== 'action') : query.mode === 'actions' ? i.kind === 'action' : i.scope === query.mode
  const kept = items
    .filter(inScope)
    .map((item, at) => ({ item, at, score: commandScore(item, query.text) }))
    .filter((x) => x.score > 0)
    .sort((a, b) => b.score - a.score || a.at - b.at)
  const groups = new Map<string, CommandItem[]>()
  const limit = query.text ? perGroup : Infinity
  for (const { item } of [...kept, ...(query.mode === 'actions' ? [] : found).map((item) => ({ item }))]) {
    const list = groups.get(item.group) ?? []
    if (list.length < limit && !list.some((x) => x.id === item.id)) list.push(item)
    groups.set(item.group, list)
  }
  // search results come first (the thing the person typed for), then pages, then actions
  const order = (g: CommandItem[]) => (g[0]!.kind === 'result' ? 0 : g[0]!.kind === 'page' ? 1 : 2)
  return [...groups.entries()].filter(([, list]) => list.length).map(([title, list]) => ({ title, items: list })).sort((a, b) => (query.text ? order(a.items) - order(b.items) : 0))
}

/** The server search the command bar calls when it has one: return `result` items, already grouped by `group`. Abort with the signal. */
export type CommandSearch = (query: CommandQuery, signal: AbortSignal) => Promise<CommandItem[]>

/** The key that opens the command bar: Ctrl+K (Windows, Linux) or Cmd+K (Mac), with no other modifier. */
export function isCommandKey(e: Pick<KeyboardEvent, 'key' | 'code' | 'ctrlKey' | 'metaKey' | 'altKey' | 'shiftKey'>): boolean {
  return (e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && (e.code === 'KeyK' || e.key.toLowerCase() === 'k')
}
