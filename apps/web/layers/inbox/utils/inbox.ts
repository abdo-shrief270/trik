/** Pure helpers for the inbox (tested in tests/unit/inbox.spec.ts). */
import { ApiError } from '../../../app/utils/problem'
import { calendarDay, isMaskedPhone } from '../../ui/utils/format'

export type InboxFilter = 'open' | 'mine' | 'unassigned' | 'closed'

/** The list endpoint's query for a filter (GET /inbox/conversations). */
export function filterQuery(filter: InboxFilter, unreadOnly: boolean) {
  const q: { status: 'open' | 'closed' | 'all'; assignee?: string; unread?: boolean } = { status: filter === 'closed' ? 'closed' : 'open' }
  if (filter === 'mine') q.assignee = 'me'
  if (filter === 'unassigned') q.assignee = 'unassigned'
  if (unreadOnly) q.unread = true
  return q
}

export const isInboxFilter = (v: unknown): v is InboxFilter => v === 'open' || v === 'mine' || v === 'unassigned' || v === 'closed'

type Content = Record<string, unknown> | null | undefined

const str = (v: unknown): string | null => (typeof v === 'string' && v.trim() ? v : null)
const obj = (v: unknown): Record<string, unknown> | null => (v && typeof v === 'object' && !Array.isArray(v) ? (v as Record<string, unknown>) : null)

export interface MessageView {
  text: string | null
  /** A non-text message: what it is (i18n key inbox.kind.<kind>). */
  kind: 'text' | 'image' | 'video' | 'audio' | 'document' | 'sticker' | 'location' | 'template' | 'buttons' | 'reply' | 'unsupported'
  /** Quick-reply buttons on an outbound message. */
  buttons: string[]
  /** Template name on an outbound template message. */
  template?: string
  caption?: string | null
}

/**
 * What a message says, whatever its shape. Inbound content holds parsed fields (text, media_id, reply…);
 * outbound content is the Cloud API object (text, template, interactive, media).
 */
export function messageView(type: string, content: Content): MessageView {
  const c = obj(content) ?? {}
  const base: MessageView = { text: null, kind: 'text', buttons: [] }

  // Outbound Cloud API shapes
  const text = obj(c.text)
  if (text && str(text.body)) return { ...base, text: str(text.body) }
  const tpl = obj(c.template)
  if (tpl) return { ...base, kind: 'template', template: str(tpl.name) ?? undefined, text: null }
  const interactive = obj(c.interactive)
  if (interactive) {
    const body = str(obj(interactive.body)?.text)
    const buttons = ((obj(interactive.action)?.buttons as unknown[]) ?? [])
      .map((b) => str(obj(obj(b)?.reply)?.title))
      .filter((t): t is string => !!t)
    // a list (products to choose from): its rows
    const rows = ((obj(interactive.action)?.sections as unknown[]) ?? [])
      .flatMap((s) => (obj(s)?.rows as unknown[]) ?? [])
      .map((r) => str(obj(r)?.title))
      .filter((t): t is string => !!t)
    return { ...base, kind: 'buttons', text: body, buttons: buttons.length ? buttons : rows }
  }

  // Inbound parsed fields (and plain outbound text)
  if (str(c.text)) return { ...base, text: str(c.text) }
  if (str(c.button_title) || str(c.reply_title)) return { ...base, kind: 'reply', text: str(c.button_title) ?? str(c.reply_title) }

  const media = ['image', 'video', 'audio', 'document', 'sticker'] as const
  for (const m of media) {
    if (type === m || obj(c[m])) return { ...base, kind: m, caption: str(c.caption) ?? str(obj(c[m])?.caption) }
  }
  if (type === 'location' || obj(c.location)) return { ...base, kind: 'location' }
  if (type === 'interactive' || type === 'button') return { ...base, kind: 'reply', text: str(c.title) }
  return { ...base, kind: 'unsupported' }
}

/** How many products a sent list really holds (rows of a list, or items of a Meta catalogue's); null when the message is not a list. */
export function productsInList(content: unknown): number | null {
  const list = (v: unknown) => (Array.isArray(v) ? (v as Record<string, unknown>[]) : [])
  const sections = list((content as { interactive?: { action?: { sections?: unknown } } } | null | undefined)?.interactive?.action?.sections)
  return sections.length ? sections.reduce((n, s) => n + (list(s.rows).length || list(s.product_items).length), 0) : null
}

/** Time left in the 24-hour reply window, as hours and minutes, or null once it has closed. */
export function windowLeft(closesAt: string | null | undefined, now: number): { hours: number; minutes: number } | null {
  if (!closesAt) return null
  const ms = Date.parse(closesAt) - now
  if (!Number.isFinite(ms) || ms <= 0) return null
  const minutes = Math.floor(ms / 60_000)
  return { hours: Math.floor(minutes / 60), minutes: minutes % 60 }
}

/** Whether a message comes before another in the thread: the API's order, by time, then by id within one second. */
export function isOlder(m: { id?: string; created_at?: string }, than: { id?: string; created_at?: string } | undefined): boolean {
  const [a, b] = [Date.parse(m.created_at ?? ''), Date.parse(than?.created_at ?? '')]
  return a < b || (a === b && (m.id ?? '') < (than?.id ?? ''))
}

/** Messages (newest first from the API) → oldest first, grouped by calendar day (the shop's). */
export function groupByDay<T extends { created_at?: string }>(newestFirst: T[]): { day: string; items: T[] }[] {
  const groups: { day: string; items: T[] }[] = []
  for (const m of [...newestFirst].reverse()) {
    const day = calendarDay(m.created_at)
    const last = groups[groups.length - 1]
    if (last && last.day === day) last.items.push(m)
    else groups.push({ day, items: [m] })
  }
  return groups
}

/** Who has the conversation now, on 409 `assignee-changed` (null: nobody); undefined for any other failure. */
export function assigneeNow(e: unknown): string | null | undefined {
  if (!(e instanceof ApiError) || e.code !== 'assignee-changed') return undefined
  const current = e.problem.extra?.current as { assignee_id?: unknown } | null | undefined
  return typeof current?.assignee_id === 'string' ? current.assignee_id : null
}

export type Tone = 'neutral' | 'indigo' | 'success' | 'warning' | 'danger' | 'ink'

/** Badge tone per order status. Ink (with the lime tick) only for a confirmed order. */
export function orderTone(status: string): Tone {
  switch (status) {
    case 'confirmed':
      return 'ink'
    case 'ready_to_ship':
    case 'shipped':
    case 'delivered':
      return 'success'
    case 'awaiting_deposit':
    case 'confirming':
      return 'warning'
    case 'cancelled':
    case 'returned':
      return 'danger'
    default:
      return 'indigo'
  }
}

/** The bands of the seller's own limit, as the API cuts them (Orders\Domain\RiskBand): high from the limit, medium in the 20 points below. */
export const riskBands = (limit: number) => ({ high_from: limit, medium_from: Math.max(0, limit - 20) })

/**
 * The risk band of a score: by the seller's bands where the page has them (GET /confirmation/summary, or `riskBands` of
 * an order's `threshold`), else by the limit a shop starts with (70). One rule, so an order never reads "Medium" beside a list that calls it low.
 */
export function riskLevel(score: number, bands?: { high_from: number; medium_from: number } | null): 'high' | 'medium' | 'low' {
  const { high_from, medium_from } = bands ?? riskBands(70)
  return score >= high_from ? 'high' : score >= medium_from ? 'medium' : 'low'
}

interface Sortable { id?: string; last_message?: { at?: string }; response?: { awaiting_since?: string | null } }
/** What a list is ordered by: its newest message, or since when the customer waits. */
const sortedAt = (c: Sortable | undefined, sort: ListSort): string => (sort === 'oldest_waiting' ? c?.response?.awaiting_since : c?.last_message?.at) ?? ''
export type ListSort = 'newest' | 'oldest_waiting'

/**
 * A background refresh of the first page: it replaces what it covers (a conversation that left the filter is gone from
 * it), and the loaded rows after its last one stay. `more`: there are pages after it.
 */
export function refreshedList<T extends Sortable>(first: T[], loaded: T[], sort: ListSort, more: boolean): T[] {
  const ids = new Set(first.map((c) => c.id))
  const edge = sortedAt(first.at(-1), sort)
  // the waiting list ends where nobody waits any more: rows after a last page would be of people already answered
  const beyond = edge && (more || sort === 'newest') ? loaded.filter((c) => !ids.has(c.id) && sortedAt(c, sort) && (sort === 'newest' ? sortedAt(c, sort) < edge : sortedAt(c, sort) > edge)) : []
  return mergeConversations(first, beyond, sort)
}

/** Keeps the list's order (newest activity first, or the longest wait) while merging a refreshed first page into loaded pages. */
export function mergeConversations<T extends Sortable>(fresh: T[], loaded: T[], sort: ListSort = 'newest'): T[] {
  const byId = new Map<string, T>()
  for (const c of loaded) if (c.id) byId.set(c.id, c)
  for (const c of fresh) if (c.id) byId.set(c.id, c)
  const at = (c: T) => Date.parse(sortedAt(c, sort)) || 0
  return [...byId.values()].sort((a, b) => (sort === 'newest' ? at(b) - at(a) : at(a) - at(b)))
}

/** Two in-app locations (`/inbox?f=mine&c=1`) are the same page: same path, same query whatever its order; the hash is ignored. */
export function sameLocation(a: string, b: string): boolean {
  const parts = (full: string) => {
    const [path = '', query = ''] = (full.split('#')[0] ?? '').split('?')
    return `${path.replace(/\/+$/, '') || '/'}?${query.split('&').filter(Boolean).sort().join('&')}`
  }
  return parts(a) === parts(b)
}

/**
 * Leaving a view that was opened with a history entry (list → chat → customer panel): when the entry before this
 * one is where we are going, step back to it, so the browser's Back button does not have to be pressed twice. A
 * view opened from a link or a refresh has no such entry: replace instead. `previous` is `history.state.back`.
 */
export function leaveByGoingBack(previous: unknown, target: string): boolean {
  return typeof previous === 'string' && sameLocation(previous, target)
}

/** Does a conversation match what was typed in the list's search box (name, or phone digits)? An empty search matches all. */
export function matchesConversation(c: { contact?: { name?: string | null; phone?: string | null } | null; last_message?: { preview?: string | null } | null }, search: string): boolean {
  const q = search.trim().toLowerCase()
  if (!q) return true
  const digits = q.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).replace(/\D/g, '')
  // a masked phone (#85) has only its first and last digits: never matched
  if (digits.length >= 3 && !isMaskedPhone(c.contact?.phone) && (c.contact?.phone ?? '').replace(/\D/g, '').includes(digits.replace(/^0+/, ''))) return true
  return (c.contact?.name ?? '').toLowerCase().includes(q) || (c.last_message?.preview ?? '').toLowerCase().includes(q)
}

export interface OrderMark { id: string; created_at: string; order: { id: string; number?: string; total?: unknown } }

/**
 * The orders created from this conversation (#112) as entries of the chat timeline, newest first with the messages.
 * An order older than the oldest loaded message waits until that page of history is loaded (`hasOlder`).
 */
export function withOrderMarks<M extends { id?: string; created_at?: string }, O extends { id: string; number?: string; conversation_id?: string | null; placed_at?: string }>(
  messages: readonly M[], orders: readonly O[] | null | undefined, conversationId: string | null | undefined, hasOlder: boolean,
): (M | (OrderMark & { order: O }))[] {
  const oldest = messages.at(-1)?.created_at ?? ''
  const marks = (orders ?? [])
    .filter((o) => !!conversationId && o.conversation_id === conversationId && !!o.placed_at && (!hasOlder || (o.placed_at ?? '') >= oldest))
    .map((o) => ({ id: `order-${o.id}`, created_at: o.placed_at as string, order: o }))
  if (!marks.length) return [...messages]
  return [...messages, ...marks].sort((a, b) => Date.parse(b.created_at ?? '') - Date.parse(a.created_at ?? ''))
}

export const isOrderMark = (e: unknown): e is OrderMark => !!e && typeof e === 'object' && 'order' in e && String((e as { id?: unknown }).id).startsWith('order-')
