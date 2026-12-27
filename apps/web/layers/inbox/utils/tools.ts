/**
 * Pure helpers for the inbox tools: views and search, notes and mentions, quick replies, who else is in a
 * conversation, tags, priority, snooze and bulk actions. Tested in tests/unit/inboxTools.spec.ts.
 */
import { formatDate, formatTime, toWesternDigits, zoneOffsetMinutes } from '../../ui/utils/format'
import { pressValue } from '../../ui/utils/filters'
import type { IconName } from '../../ui/utils/icons'
import { isOrderFilter, type OrderFilter } from './orders'

// ---------- views and filters ----------

export type InboxQueue = 'open' | 'mine' | 'unassigned' | 'mentions' | 'snoozed' | 'closed'
export const INBOX_QUEUES: readonly InboxQueue[] = ['open', 'mine', 'unassigned', 'mentions', 'snoozed', 'closed']
export const isInboxQueue = (v: unknown): v is InboxQueue => typeof v === 'string' && (INBOX_QUEUES as readonly string[]).includes(v)

export type Priority = 'none' | 'low' | 'high' | 'urgent'
/** Most pressing first: the order the menus and filters list them in. */
export const PRIORITIES: readonly Priority[] = ['urgent', 'high', 'low', 'none']
const isPriority = (v: string): v is Priority => (PRIORITIES as readonly string[]).includes(v)

/** `?pr=high,urgent` (or a saved view's `priority`) as a clean list, in the menu's order. */
export function parsePriorities(v: unknown): Priority[] {
  if (typeof v !== 'string') return []
  const asked = new Set(v.split(',').map((p) => p.trim()).filter(isPriority))
  return PRIORITIES.filter((p) => asked.has(p))
}

/**
 * What the list shows: a queue, narrowed by what is chosen in each field. Fields add up; the values of one field are
 * alternatives. An empty list: that field narrows nothing.
 */
export interface InboxViewState {
  queue: InboxQueue
  /** By the customer's open order (W1): has one, has none, or what it waits for. */
  order: OrderFilter[]
  channel: InboxChannel[]
  /** WhatsApp numbers (#267). */
  number: string[]
  /** Teammates, by user id. */
  assignee: string[]
  /** Teams (#84); `none`: conversations of no team. */
  team: string[]
  tag: string[]
  priority: Priority[]
  unread: boolean
  /** Past the response target (#231). */
  overdue: boolean
  /** The longest wait first, and only the conversations a customer waits in; else newest activity first. */
  sort: 'oldest_waiting' | null
}
/** The fields that hold values, in the side panel's order. */
export const VIEW_FIELDS = ['order', 'channel', 'number', 'assignee', 'team', 'tag', 'priority'] as const
export type ViewField = (typeof VIEW_FIELDS)[number]
/**
 * The fields whose filter GET /inbox/conversations takes as a list. The others take one value, so there another choice
 * replaces the first (and the mark is round). When the API takes a list for one of them, add it here: the address, the
 * query, saved views and the screens follow.
 */
export const LIST_FIELDS: readonly ViewField[] = ['channel', 'priority']

export type InboxChannel = 'whatsapp' | 'messenger' | 'instagram' | 'webchat'
export const INBOX_CHANNELS: readonly InboxChannel[] = ['whatsapp', 'instagram', 'messenger', 'webchat']
/** `?ch=instagram,messenger` as a clean list, in the menu's order. */
export function parseChannels(v: unknown): InboxChannel[] {
  if (typeof v !== 'string') return []
  const asked = new Set(v.split(',').map((c) => c.trim()))
  return INBOX_CHANNELS.filter((c) => asked.has(c))
}

/** The list filters of GET /inbox/conversations (and what a saved view keeps). */
export interface ViewFilters {
  status?: 'open' | 'closed' | 'all'
  assignee?: string
  unread?: boolean
  tag?: string
  priority?: string
  snoozed?: 'exclude' | 'only' | 'include'
  mentioned?: boolean
  q?: string
  /** A team id, or `none`. */
  team?: string
  overdue?: boolean
  /** A WhatsApp number's id (#267). */
  number?: string
  /** Comma-separated channels (WP26). Not part of a saved view: see `savableFilters`. */
  channel?: string
  order?: OrderFilter
  /** A saved view keeps it beside its filters. */
  sort?: 'oldest_waiting'
}

/**
 * The list endpoint's query for a view. A search from the default queue looks everywhere (closed and snoozed
 * conversations too): someone looking for a customer should not have to guess the queue first.
 */
export function viewFilters(state: InboxViewState, q?: string | null): ViewFilters {
  const f: ViewFilters = { status: state.queue === 'closed' ? 'closed' : state.queue === 'mentions' ? 'all' : 'open' }
  const list = (field: ViewField) => state[field].join(',')
  if (state.queue === 'mine') f.assignee = 'me'
  else if (state.queue === 'unassigned') f.assignee = 'unassigned'
  else if (state.assignee.length) f.assignee = list('assignee')
  if (state.channel.length) f.channel = INBOX_CHANNELS.filter((c) => state.channel.includes(c)).join(',')
  if (state.queue === 'mentions') Object.assign(f, { mentioned: true, snoozed: 'include' })
  if (state.queue === 'snoozed') f.snoozed = 'only'
  if (state.tag.length) f.tag = list('tag')
  if (state.priority.length) f.priority = PRIORITIES.filter((p) => state.priority.includes(p)).join(',')
  if (state.unread) f.unread = true
  if (state.team.length) f.team = list('team')
  if (state.overdue) f.overdue = true
  if (state.number.length) f.number = list('number')
  if (state.order.length) f.order = list('order') as OrderFilter // one value, until `order` is in LIST_FIELDS
  if (state.sort) f.sort = state.sort
  if (q) {
    f.q = q
    if (state.queue === 'open') Object.assign(f, { status: 'all', snoozed: 'include' })
  }
  return f
}

/** `a,b` as the values a field may hold: as many as the API takes. */
function values(field: ViewField, v: unknown): string[] {
  const all = typeof v === 'string' ? [...new Set(v.split(',').map((x) => x.trim()).filter(Boolean))] : []
  return LIST_FIELDS.includes(field) ? all : all.slice(0, 1)
}
/** The fields' values from an address or a saved view; anything malformed is left out, and so is a teammate in a queue that says whose conversations it has. */
function fieldsFrom(read: (field: ViewField) => unknown, queue: InboxQueue): Pick<InboxViewState, ViewField> {
  return {
    order: values('order', read('order')).filter(isOrderFilter),
    channel: parseChannels(read('channel')),
    number: values('number', read('number')),
    assignee: OWNED_QUEUES.includes(queue) ? [] : values('assignee', read('assignee')),
    team: values('team', read('team')),
    tag: values('tag', read('tag')),
    priority: parsePriorities(read('priority')),
  }
}
/** "Assigned to me" and "Unassigned" say whose conversations they are: a teammate beside them would contradict them. */
export const OWNED_QUEUES: readonly InboxQueue[] = ['mine', 'unassigned']

/** What pressing a queue changes: the filters stay, but for a teammate where the queue itself says whose they are. */
export const queuePatch = (queue: InboxQueue): Partial<InboxViewState> => ({ queue, ...(OWNED_QUEUES.includes(queue) ? { assignee: [] } : {}) })

/**
 * What pressing one value of a field changes: on or off, beside every other field and the queue. Two pairs can't both be
 * true, and there the last press wins: a teammate in "Assigned to me" or "Unassigned" (the queue becomes All open), and
 * a WhatsApp number with another channel (a number is WhatsApp's own).
 */
export function fieldPatch(s: InboxViewState, field: ViewField, value: string): Partial<InboxViewState> {
  const next = pressValue(s[field], value, { many: LIST_FIELDS.includes(field) })
  const added = next.includes(value)
  return {
    [field]: next,
    ...(added && field === 'assignee' && OWNED_QUEUES.includes(s.queue) ? { queue: 'open' as const } : {}),
    ...(added && field === 'number' && s.channel.some((c) => c !== 'whatsapp') ? { channel: [] } : {}),
    ...(added && field === 'channel' && value !== 'whatsapp' && s.number.length ? { number: [] } : {}),
  }
}

/** A saved view's filters back as a view (and its search text). */
export function stateFromFilters(f: ViewFilters | null | undefined): { state: InboxViewState; q: string } {
  const v = f ?? {}
  const queue: InboxQueue = v.mentioned ? 'mentions' : v.snoozed === 'only' ? 'snoozed' : v.status === 'closed' ? 'closed' : v.assignee === 'me' ? 'mine' : v.assignee === 'unassigned' ? 'unassigned' : 'open'
  return { state: { queue, ...fieldsFrom((field) => v[field], queue), unread: v.unread === true, overdue: v.overdue === true, sort: null }, q: v.q ?? '' }
}

/** The `filters` of a saved view (POST /inbox/views): the list's without the channel, which the API does not store, and the sort, which is a field of its own. */
export function savableFilters(f: ViewFilters): ViewFilters {
  const { channel: _channel, sort: _sort, ...rest } = f
  return rest
}

/** Two filter sets ask for the same list (key order and empty values aside). */
export function sameFilters(a: ViewFilters, b: ViewFilters): boolean {
  const norm = (f: ViewFilters) => JSON.stringify(Object.entries(f).filter(([, v]) => v !== undefined && v !== false && v !== '').sort(([x], [y]) => x.localeCompare(y)))
  return norm(a) === norm(b)
}

interface SavedList { filters?: ViewFilters | null; sort?: string | null }
/** A saved view, sorted as it was saved, back as a view (and its search text). */
export function stateFromView(v: SavedList): { state: InboxViewState; q: string } {
  const { state, q } = stateFromFilters(v.filters)
  return { state: { ...state, sort: v.sort === 'oldest_waiting' ? v.sort : null }, q }
}
/** Is this saved view the list on screen (`f`: its filters)? The sort counts: the same filters sorted another way are another view. So does a channel, which no view keeps. */
export const sameView = (v: SavedList, f: ViewFilters): boolean => !f.channel && sameFilters(v.filters ?? {}, savableFilters(f)) && (v.sort === 'oldest_waiting') === (f.sort === 'oldest_waiting')

/** How many filters are on, each value one: as many as the chips above the list. */
export const narrowingCount = (s: InboxViewState): number =>
  VIEW_FIELDS.reduce((n, field) => n + s[field].length, 0) + [s.unread, s.overdue, s.sort].filter(Boolean).length

const URL_KEY: Record<ViewField, string> = { order: 'or', channel: 'ch', number: 'num', assignee: 'as', team: 'team', tag: 'tag', priority: 'pr' }

/** The view as the inbox's URL query (`/inbox?f=…`): what the side panel links to and the page reads back. */
export function viewQuery(s: InboxViewState): Record<string, string | undefined> {
  return {
    f: s.queue,
    ...Object.fromEntries(VIEW_FIELDS.map((field) => [URL_KEY[field], s[field].join(',') || undefined])),
    un: s.unread ? '1' : undefined,
    od: s.overdue ? '1' : undefined,
    so: s.sort ? 'waiting' : undefined,
  }
}

/** The inbox's URL query back as a view; anything missing or malformed falls back to the open queue, not narrowed. */
export function viewFromQuery(q: Record<string, unknown>): InboxViewState {
  const queue = isInboxQueue(q.f) ? q.f : 'open'
  return { queue, ...fieldsFrom((field) => q[URL_KEY[field]], queue), unread: q.un === '1', overdue: q.od === '1', sort: q.so === 'waiting' ? 'oldest_waiting' : null }
}

/** A queue with nothing narrowing it. */
export const wholeQueue = (queue: InboxQueue = 'open'): InboxViewState => ({ queue, order: [], channel: [], number: [], assignee: [], team: [], tag: [], priority: [], unread: false, overdue: false, sort: null })

// ---------- response targets (#231) ----------

/** A reply is "due soon" in the last 15 minutes before its target. */
export const DUE_SOON_MS = 15 * 60_000

export interface ResponseWait { awaiting_since?: string | null; due_at?: string | null; overdue?: boolean; breached_at?: string | null }

/**
 * Where a waiting customer stands against the response target: `overdue` (past it: the API said so, or our clock has
 * reached `due_at` before the next refresh), `soon` (15 minutes or less left), else nothing to show. `minutes`:
 * whole minutes late (overdue) or left (soon), at least 1.
 */
export function dueState(response: ResponseWait | null | undefined, now: number): { state: 'overdue' | 'soon'; minutes: number } | null {
  const due = Date.parse(response?.due_at ?? '')
  if (!response || !Number.isFinite(due)) return response?.overdue ? { state: 'overdue', minutes: 1 } : null
  const left = due - now
  if (response.overdue || left <= 0) return { state: 'overdue', minutes: Math.max(1, Math.floor(-left / 60_000)) }
  return left <= DUE_SOON_MS ? { state: 'soon', minutes: Math.max(1, Math.ceil(left / 60_000)) } : null
}

/** Minutes as the badge says them: under an hour in minutes, then hours (rounded down), then days. */
export function waitParts(minutes: number): { n: number; unit: 'min' | 'h' | 'd' } {
  if (minutes < 60) return { n: Math.max(1, minutes), unit: 'min' }
  if (minutes < 1440) return { n: Math.floor(minutes / 60), unit: 'h' }
  return { n: Math.floor(minutes / 1440), unit: 'd' }
}

// ---------- search ----------

export interface SearchTerm {
  /** What goes to the API: trimmed, Western digits, at most 100 characters. */
  q: string
  kind: 'phone' | 'text'
  /** Long enough to search message text too (3 characters); 2 finds names only. */
  messages: boolean
  /** A phone number needs 4 digits to be found by its start. */
  shortPhone: boolean
}

/** What was typed in the search box as an API search, or null when it is too short to send (under 2 characters). */
export function searchTerm(raw: string): SearchTerm | null {
  const q = [...toWesternDigits(raw).trim().replace(/\s+/g, ' ')].slice(0, 100).join('')
  const length = [...q].length
  if (length < 2) return null
  const phone = /^[+\d\s()-]+$/.test(q)
  const digits = q.replace(/\D/g, '').length
  return { q, kind: phone ? 'phone' : 'text', messages: !phone && length >= 3, shortPhone: phone && digits < 4 }
}

/** One character as the search compares it (same length, so positions in the original text still hold). */
function fold(ch: string): string {
  const c = toWesternDigits(ch)
  if ('أإآٱ'.includes(c)) return 'ا'
  if (c === 'ى') return 'ي'
  if (c === 'ة') return 'ه'
  const lower = c.toLowerCase()
  return lower.length === c.length ? lower : c
}
const foldAll = (text: string) => [...text].map(fold).join('')

/**
 * A text cut where it matches the search, to mark the match without `v-html`:
 * `highlightParts('منى أحمد', 'احمد')` → [{ text: 'منى ' }, { text: 'أحمد', hit: true }].
 */
export function highlightParts(text: string, q: string | null | undefined): { text: string; hit?: boolean }[] {
  const needle = foldAll((q ?? '').trim())
  if (!text || !needle) return text ? [{ text }] : []
  const hay = foldAll(text)
  if (hay.length !== text.length) return [{ text }]
  const parts: { text: string; hit?: boolean }[] = []
  let from = 0
  for (let at = hay.indexOf(needle); at !== -1; at = hay.indexOf(needle, from)) {
    if (at > from) parts.push({ text: text.slice(from, at) })
    parts.push({ text: text.slice(at, at + needle.length), hit: true })
    from = at + needle.length
  }
  if (from < text.length) parts.push({ text: text.slice(from) })
  return parts
}

/**
 * A search result's snippet (#548) as parts to print: what came before the match, the match (marked) and what came
 * after. The API sends the three as plain text, so they are printed as text, never as HTML; line breaks and runs of
 * spaces become one space (a list row is one line). `[]` when there is nothing to show.
 */
export function snippetParts(snippet: { before?: string | null; text?: string | null; after?: string | null } | null | undefined): { text: string; hit?: boolean }[] {
  if (!snippet) return []
  const flat = (v: string | null | undefined) => (typeof v === 'string' ? v.replace(/\s+/g, ' ') : '')
  const before = flat(snippet.before).replace(/^ /, '')
  const text = flat(snippet.text)
  const after = flat(snippet.after).replace(/ $/, '')
  if (!text.trim()) return []
  return [...(before ? [{ text: before }] : []), { text, hit: true }, ...(after ? [{ text: after }] : [])]
}

// ---------- notes and mentions ----------

export interface Person { id: string; name: string }

const isSpace = (ch: string | undefined) => ch === undefined || /\s/.test(ch)

/** The `@name` being typed at the caret (after a space or at the start, on one line), or null. */
export function mentionQuery(text: string, caret: number): { start: number; query: string } | null {
  const before = text.slice(0, caret)
  const start = before.lastIndexOf('@')
  if (start === -1 || !isSpace(before[start - 1])) return null
  const query = before.slice(start + 1)
  if (query.length > 30 || /[\n@]/.test(query) || query.startsWith(' ')) return null
  return { start, query }
}

/** Team members a mention query offers: not yourself, names that start with it first, then names that hold it. */
export function filterPeople(people: readonly Person[], query: string, me?: string | null, max = 8): Person[] {
  const q = foldAll(query.trim())
  const rest = people.filter((p) => p.id !== me && p.name)
  const starts = rest.filter((p) => foldAll(p.name).startsWith(q))
  const holds = q ? rest.filter((p) => !starts.includes(p) && foldAll(p.name).includes(q)) : []
  return [...starts, ...holds].slice(0, max)
}

/** Puts `@Name ` where the query was; `caret` is where typing goes on. */
export function applyMention(text: string, start: number, caret: number, name: string): { text: string; caret: number } {
  const inserted = `@${name} `
  return { text: text.slice(0, start) + inserted + text.slice(caret).replace(/^ /, ''), caret: start + inserted.length }
}

/** Where `@Name` stands in a note, for each named person: longest names first, so "@Sara Ali" is not read as "@Sara". */
function mentionSpans(body: string, people: readonly Person[]): { from: number; to: number; person: Person }[] {
  const spans: { from: number; to: number; person: Person }[] = []
  for (const person of [...people].filter((p) => p.name).sort((a, b) => b.name.length - a.name.length)) {
    const token = `@${person.name}`
    for (let at = body.indexOf(token); at !== -1; at = body.indexOf(token, at + token.length)) {
      const to = at + token.length
      const boundary = to >= body.length || !/[\p{L}\p{N}_]/u.test(body[to]!)
      if (boundary && isSpace(body[at - 1]) && !spans.some((s) => at < s.to && to > s.from)) spans.push({ from: at, to, person })
    }
  }
  return spans.sort((a, b) => a.from - b.from)
}

/**
 * Who a note mentions: the team members whose `@Name` is still in the text when it is saved (a mention that was
 * deleted again notifies nobody). Two people with one name: the ones picked from the list (`picked`), else the first.
 * The API takes at most 10.
 */
export function mentionIds(body: string, people: readonly Person[], picked: readonly string[] = []): string[] {
  const named = new Map<string, Person[]>()
  for (const s of mentionSpans(body, people)) if (!named.has(s.person.name)) named.set(s.person.name, people.filter((p) => p.name === s.person.name))
  const ids: string[] = []
  for (const same of named.values()) {
    const chosen = same.filter((p) => picked.includes(p.id))
    for (const p of chosen.length ? chosen : same.slice(0, 1)) if (!ids.includes(p.id)) ids.push(p.id)
  }
  return ids.slice(0, 10)
}

/** A note's text cut at its mentions, to show them as chips. The text itself is rendered as text, never as HTML. */
export function noteParts(body: string, mentioned: readonly Person[]): { text: string; mention?: boolean }[] {
  const parts: { text: string; mention?: boolean }[] = []
  let from = 0
  for (const s of mentionSpans(body, mentioned)) {
    if (s.from > from) parts.push({ text: body.slice(from, s.from) })
    parts.push({ text: body.slice(s.from, s.to), mention: true })
    from = s.to
  }
  if (from < body.length) parts.push({ text: body.slice(from) })
  return parts
}

export interface NoteMark<N> { id: string; created_at: string; note: N }

/** Notes between the timeline's entries (messages and order marks), newest first like them. */
export function withNotes<E extends { id?: string; created_at?: string }, N extends { id: string; created_at: string }>(entries: readonly E[], notes: readonly N[]): (E | NoteMark<N>)[] {
  if (!notes.length) return [...entries]
  const marks: NoteMark<N>[] = notes.map((note) => ({ id: `note-${note.id}`, created_at: note.created_at, note }))
  return [...entries, ...marks].sort((a, b) => Date.parse(b.created_at ?? '') - Date.parse(a.created_at ?? ''))
}
export const isNoteMark = (e: unknown): e is NoteMark<unknown> => !!e && typeof e === 'object' && 'note' in e && String((e as { id?: unknown }).id).startsWith('note-')

/**
 * The notes after a refresh of the newest page: that page's notes replace everything in its time span (so an edited
 * note changes and a deleted one goes), older ones loaded with older pages stay. `from` is the page's oldest
 * message; null when the page is the whole conversation.
 */
export function mergeNotes<N extends { id: string; created_at: string }>(loaded: readonly N[], fresh: readonly N[], from: string | null): N[] {
  const ids = new Set(fresh.map((n) => n.id))
  const kept = from ? loaded.filter((n) => !ids.has(n.id) && n.created_at < from) : []
  return [...fresh, ...kept].sort((a, b) => Date.parse(b.created_at) - Date.parse(a.created_at))
}

// ---------- quick replies ----------

export interface QuickReplyLike { id: string; title: string; shortcut: string; usage_count?: number }

/** The `/shortcut` being typed at the caret (at the start or after a space, no spaces in it), or null. */
export function slashQuery(text: string, caret: number): { start: number; query: string } | null {
  const before = text.slice(0, caret)
  const start = before.lastIndexOf('/')
  if (start === -1 || !isSpace(before[start - 1])) return null
  const query = before.slice(start + 1)
  if (query.length > 32 || /\s/.test(query)) return null
  return { start, query }
}

/** Quick replies for what was typed after `/`: shortcuts that start with it, then titles that hold it; most used first. */
export function filterQuickReplies<Q extends QuickReplyLike>(list: readonly Q[], query: string, max = 8): Q[] {
  const q = foldAll(query.replace(/^\//, '').trim())
  const byUse = (a: Q, b: Q) => (b.usage_count ?? 0) - (a.usage_count ?? 0)
  const starts = list.filter((r) => foldAll(r.shortcut).startsWith(q)).sort(byUse)
  const holds = q ? list.filter((r) => !starts.includes(r) && foldAll(r.title).includes(q)).sort(byUse) : []
  return [...starts, ...holds].slice(0, max)
}

/** Puts the filled-in reply where `/shortcut` was, to be edited before sending. */
export function applyQuickReply(text: string, start: number, caret: number, reply: string): { text: string; caret: number } {
  return { text: text.slice(0, start) + reply + text.slice(caret), caret: start + reply.length }
}

/** A shortcut as the API keeps it: no slash, lower case; null when it holds anything but letters, digits, `_`, `-`. */
export function cleanShortcut(raw: string): string | null {
  const s = toWesternDigits(raw).trim().replace(/^\//, '').toLowerCase()
  return /^[\p{L}\p{N}_-]{1,32}$/u.test(s) ? s : null
}

// ---------- who else is here (collision) ----------

export interface Viewer { user_id: string; state: 'viewing' | 'typing'; expires_at: string }

/** The teammates in a conversation right now (not you, not expired): who is typing, who is only looking. */
export function othersPresent(viewers: readonly Viewer[], me: string | null | undefined, now: number): { typing: string[]; viewing: string[] } {
  const live = viewers.filter((v) => v.user_id !== me && Date.parse(v.expires_at) > now)
  return { typing: live.filter((v) => v.state === 'typing').map((v) => v.user_id), viewing: live.filter((v) => v.state === 'viewing').map((v) => v.user_id) }
}

export type PresenceState = 'viewing' | 'typing' | 'left'

/**
 * The presence heartbeat of one browser tab: `viewing` (or `typing`) every 10 seconds while a conversation is open,
 * `left` when it is closed or changed, nothing while the tab is hidden (`left` once on hiding, a beat at once on
 * coming back). A change between viewing and typing is sent at once.
 */
export function createHeartbeat(send: (conversation: string, state: PresenceState) => unknown, every = 10_000) {
  let current: string | null = null
  let typing = false
  let visible = true
  let timer: ReturnType<typeof setInterval> | undefined

  const beat = () => { if (current && visible) send(current, typing ? 'typing' : 'viewing') }
  function close() {
    clearInterval(timer)
    timer = undefined
    if (current && visible) send(current, 'left')
    current = null
    typing = false
  }
  return {
    open(conversation: string | null) {
      if (conversation === current) return
      close()
      if (!conversation) return
      current = conversation
      beat()
      timer = setInterval(beat, every)
    },
    setTyping(value: boolean) {
      if (value === typing || !current) return
      typing = value
      beat()
    },
    setVisible(value: boolean) {
      if (value === visible) return
      if (!value && current) send(current, 'left')
      visible = value
      if (value) beat()
    },
    close,
    get conversation() { return current },
  }
}

/** The newest message the agent has seen that the server knows (not one still being sent): `last_seen_message_id`. */
export function lastSeenMessageId(newestFirst: readonly { id?: string; local?: unknown }[]): string | undefined {
  return newestFirst.find((m) => m.id && !m.local && !m.id.startsWith('local-'))?.id
}

// ---------- tags and priority ----------

export const TAG_COLORS = ['gray', 'red', 'orange', 'amber', 'green', 'teal', 'blue', 'indigo', 'purple', 'pink'] as const
export type TagColor = (typeof TAG_COLORS)[number]

/** The API's tag palette as tokens (each 4.5:1 or more on white; no lime: lime only means "confirmed"). */
export const TAG_DOT: Record<TagColor, string> = {
  gray: 'bg-muted', red: 'bg-danger', orange: 'bg-risk-medium', amber: 'bg-warning', green: 'bg-success',
  teal: 'bg-tag-teal', blue: 'bg-tag-blue', indigo: 'bg-indigo', purple: 'bg-tag-purple', pink: 'bg-tag-pink',
}
export const tagDot = (color: string | null | undefined): string => TAG_DOT[color as TagColor] ?? TAG_DOT.gray

/** Icon and text colour per priority: never colour alone, the icon and the word say it too. */
export const PRIORITY_STYLE: Record<Priority, { icon: IconName; text: string }> = {
  urgent: { icon: 'alert', text: 'text-danger' },
  high: { icon: 'arrowUp', text: 'text-warning' },
  low: { icon: 'arrowDown', text: 'text-muted' },
  none: { icon: 'minus', text: 'text-muted' },
}

/** Ticking a tag on or off a conversation's list (at most 10 tags, the API's limit). */
export function toggleTag(ids: readonly string[], id: string, max = 10): string[] {
  if (ids.includes(id)) return ids.filter((x) => x !== id)
  return ids.length >= max ? [...ids] : [...ids, id]
}

// ---------- snooze ----------

const pad = (n: number) => String(n).padStart(2, '0')
/** An instant on the wall clock of a time zone, as a `datetime-local` value ("2026-12-14T15:04"). */
export function wallClock(at: Date, timeZone: string): string {
  return new Date(at.getTime() + zoneOffsetMinutes(at, timeZone) * 60_000).toISOString().slice(0, 16)
}

/**
 * "Later today": three hours from now, on the hour, while that is still today where the workspace is (and before
 * 22:00, when "tomorrow 9:00" is the better choice); else null. An instant, so no zone is guessed again.
 */
export function laterToday(now: Date, timeZone: string): string | null {
  const at = new Date(Math.ceil((now.getTime() + 3 * 3_600_000) / 3_600_000) * 3_600_000)
  const wall = wallClock(at, timeZone)
  if (wall.slice(0, 10) !== wallClock(now, timeZone).slice(0, 10) || Number(wall.slice(11, 13)) >= 22) return null
  return at.toISOString()
}

/** The earliest and latest a custom snooze may end (the API: 1 minute to 90 days ahead), as `datetime-local` values. */
export function snoozeBounds(now: Date, timeZone: string): { min: string; max: string } {
  return { min: wallClock(new Date(now.getTime() + 2 * 60_000), timeZone), max: wallClock(new Date(now.getTime() + 90 * 86_400_000 - 60_000), timeZone) }
}

/**
 * A `datetime-local` value as the API's `until`: no offset, so the API reads it in the workspace's time zone
 * (never the browser's). Null when it is empty, malformed or outside the bounds.
 */
export function customUntil(value: string, bounds: { min: string; max: string }): string | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(value)
  if (!m) return null
  const v = `${m[1]}-${m[2]}-${m[3]}T${m[4]}:${m[5]}`
  const probe = new Date(`${v}:00Z`)
  if (Number.isNaN(probe.getTime()) || `${probe.getUTCFullYear()}-${pad(probe.getUTCMonth() + 1)}-${pad(probe.getUTCDate())}` !== v.slice(0, 10)) return null
  return v >= bounds.min && v <= bounds.max ? `${v}:00` : null
}

export type SnoozeChoice = { until: string } | { preset: 'tomorrow' | 'next_week' }

// ---------- bulk actions ----------

export interface BulkSummary { done: number; unchanged: number; notFound: number; failed: number; errors: Record<string, number> }

/** One line per outcome of a bulk request ("18 done, 2 unchanged"): counts by result, errors by their code. */
export function bulkSummary(results: readonly { result: string; code?: string }[]): BulkSummary {
  const s: BulkSummary = { done: 0, unchanged: 0, notFound: 0, failed: 0, errors: {} }
  for (const r of results) {
    if (r.result === 'ok') s.done++
    else if (r.result === 'unchanged') s.unchanged++
    else if (r.result === 'not_found') s.notFound++
    else {
      s.failed++
      const code = r.code || 'unknown'
      s.errors[code] = (s.errors[code] ?? 0) + 1
    }
  }
  return s
}

/** Shift-click: the rows from the last ticked one to this one, in list order (just this one without an anchor). */
export function selectRange(ids: readonly string[], anchor: string | null, target: string): string[] {
  const a = anchor ? ids.indexOf(anchor) : -1
  const b = ids.indexOf(target)
  if (b === -1) return []
  if (a === -1) return [target]
  return ids.slice(Math.min(a, b), Math.max(a, b) + 1)
}

/** Bulk requests take at most 100 conversations. */
export const BULK_MAX = 100

/** The class of a row in a UiMenu (the inbox's menus share it). */
export const MENU_ITEM = 'flex w-full items-center gap-3 rounded-lg px-3 py-2 text-start hover:bg-paper focus:bg-paper focus:outline-none disabled:opacity-50'

/** When a snooze ends, short: the time when that is today where the workspace is, else the day and the time. */
export function untilLabel(iso: string | null | undefined, locale: string, timeZone: string, now: Date = new Date()): string {
  if (!iso) return ''
  const at = new Date(iso)
  if (Number.isNaN(at.getTime())) return ''
  const time = formatTime(at, locale, timeZone)
  return wallClock(at, timeZone).slice(0, 10) === wallClock(now, timeZone).slice(0, 10) ? time : `${formatDate(at, locale, 'short', timeZone)}, ${time}`
}
