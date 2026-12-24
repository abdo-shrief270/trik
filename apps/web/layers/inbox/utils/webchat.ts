/**
 * The website chat widget's pure logic (A15): the public API's shapes, the visitor's token, merging messages,
 * polling, retry rules, text limits, the WhatsApp hand-off link and the messages to the embedding page.
 *
 * The public API is outside `/v1` and therefore not in the OpenAPI file: these types are written by hand from
 * `apps/api/modules/Channels/src/Http/Controllers/WebchatController.php` and `Application/Webchat.php`. Every
 * answer goes through a parser here; a field that is not as expected is dropped, never shown.
 *
 *   POST /webchat/{key}/session   { visitor_token? }         → { data: WebchatSession }
 *   GET  /webchat/{key}/messages  ?after={message id}        → { data: WebchatMessage[], meta: { seen_up_to } }   (oldest first, 50)
 *   POST /webchat/{key}/messages  { text, name?, website }   → { data: WebchatMessage }
 *   POST /webchat/{key}/handoff   { language? }              → { data: { url, expires_at } }
 *
 * The visitor's token travels in `X-Visitor-Token`. No cookies, no session.
 */
import type { ApiProblem } from '../../../app/utils/problem'
import { pictureUrl } from './attachments'

export type WebchatLang = 'ar' | 'en'
export type WebchatTheme = 'light' | 'dark'

export interface WebchatSession {
  /** Whose chat it is: the shop's name, and its logo when it set one (an https picture on its own site). */
  shop: { name: string | null; logo: string | null }
  visitor_token: string
  expires_at: string | null
  greeting: Record<WebchatLang, string | null>
  /** A WhatsApp hand-off is offered (the widget has a chat link). */
  whatsapp: boolean
  /** Null when real time is not configured: poll instead. */
  realtime: { token: string; channel: string } | null
}

export interface WebchatMessage {
  id: string
  from: 'visitor' | 'business'
  text: string | null
  /** The first name of who answered; null for the visitor's own and automatic messages. */
  agent: string | null
  created_at: string
}

/** A message the visitor wrote that the API has not confirmed yet. */
export interface WebchatPending {
  localId: string
  text: string
  /** When the visitor pressed send (ms). */
  at: number
  state: 'sending' | 'failed'
  /** Why it was not sent (`failed` only). */
  reason?: WebchatSendFailure
}

// ---------- the page's address ----------

/** A widget key: 16 characters of the API's lowercase base32 (`LinkCode`: no i, l, o, u). Anything else is no widget. */
export function isWidgetKey(key: unknown): key is string {
  return typeof key === 'string' && /^[0-9a-hjkmnp-tv-z]{16}$/.test(key)
}

/** `?lang=ar|en`; Arabic unless English is asked for. */
export function widgetLang(value: unknown): WebchatLang {
  return first(value) === 'en' ? 'en' : 'ar'
}

/** `?theme=dark`; light otherwise (the shop's page decides, never the visitor's device or a seller's own setting). */
export function widgetTheme(value: unknown): WebchatTheme {
  return first(value) === 'dark' ? 'dark' : 'light'
}

function first(value: unknown): unknown {
  return Array.isArray(value) ? value[0] : value
}

/** `https://api.example/v1` + key + `messages` → `https://api.example/webchat/<key>/messages` (the routes are outside /v1). */
export function webchatUrl(apiBase: string, key: string, path: 'session' | 'messages' | 'handoff', query: Record<string, string | null | undefined> = {}): string {
  const url = new URL(`/webchat/${encodeURIComponent(key)}/${path}`, new URL(apiBase).origin)
  for (const [k, v] of Object.entries(query)) if (v) url.searchParams.set(k, v)
  return url.toString()
}

// ---------- parsing answers ----------

const isObject = (v: unknown): v is Record<string, unknown> => !!v && typeof v === 'object' && !Array.isArray(v)
const text = (v: unknown): string | null => (typeof v === 'string' && v.trim() !== '' ? v : null)

/** `{ data: … }` → the data, or the body itself when it is not wrapped. */
function unwrap(body: unknown): unknown {
  return isObject(body) && 'data' in body ? body.data : body
}

export function asWebchatSession(body: unknown): WebchatSession | null {
  const d = unwrap(body)
  if (!isObject(d) || typeof d.visitor_token !== 'string' || d.visitor_token === '' || d.visitor_token.length > 300) return null
  const greeting = isObject(d.greeting) ? d.greeting : {}
  const rt = isObject(d.realtime) && typeof d.realtime.token === 'string' && d.realtime.token !== '' && typeof d.realtime.channel === 'string' && d.realtime.channel.startsWith('webchat:')
    ? { token: d.realtime.token, channel: d.realtime.channel }
    : null
  const shop = isObject(d.shop) ? d.shop : {}
  return {
    shop: { name: text(shop.name)?.trim() ?? null, logo: pictureUrl(text(shop.logo_url)) },
    visitor_token: d.visitor_token,
    expires_at: typeof d.expires_at === 'string' ? d.expires_at : null,
    greeting: { ar: text(greeting.ar), en: text(greeting.en) },
    whatsapp: d.whatsapp === true,
    realtime: rt,
  }
}

export function asWebchatMessage(value: unknown): WebchatMessage | null {
  const m = unwrap(value)
  if (!isObject(m) || typeof m.id !== 'string' || m.id === '') return null
  if (m.from !== 'visitor' && m.from !== 'business') return null
  if (typeof m.created_at !== 'string' || Number.isNaN(Date.parse(m.created_at))) return null
  return { id: m.id, from: m.from, text: typeof m.text === 'string' ? m.text : null, agent: m.from === 'business' ? text(m.agent)?.trim() ?? null : null, created_at: m.created_at }
}

/** The newest of the visitor's messages the team has seen, from the messages' answer (`meta.seen_up_to`) or a live `messages.seen`. */
export function asWebchatSeen(body: unknown): string | null {
  if (!isObject(body)) return null
  if (body.type === 'messages.seen') return text(body.seen_up_to)
  return isObject(body.meta) ? text(body.meta.seen_up_to) : null
}

/** Which message says "Seen": the newest one of the visitor's up to the one the team has seen (every earlier one is seen too). */
export function webchatSeenId(messages: readonly WebchatMessage[], seenUpTo: string | null): string | null {
  const seen = seenUpTo ? messages.find((m) => m.id === seenUpTo) : undefined
  return seen ? messages.filter((m) => m.from === 'visitor' && byTime(m, seen) <= 0).at(-1)?.id ?? null : null
}

/** What the team has seen never goes back: an older answer that arrives late changes nothing. */
export function newerWebchatSeen(messages: readonly WebchatMessage[], now: string | null, next: string | null): string | null {
  if (!next || next === now) return now
  const [a, b] = [messages.find((m) => m.id === now), messages.find((m) => m.id === next)]
  return a && b && byTime(b, a) < 0 ? now : next
}

export function asWebchatMessages(body: unknown): WebchatMessage[] {
  const d = unwrap(body)
  return Array.isArray(d) ? d.map(asWebchatMessage).filter((m): m is WebchatMessage => m !== null) : []
}

/** A live update on the visitor's channel: `{ type: 'message.created', message }`. Anything else is ignored. */
export function asWebchatLive(data: unknown): WebchatMessage | null {
  if (!isObject(data) || data.type !== 'message.created' || !isObject(data.message)) return null
  return asWebchatMessage(data.message)
}

/** The greeting in the widget's language, else in the other one, else none. */
export function webchatGreeting(session: Pick<WebchatSession, 'greeting'> | null, lang: WebchatLang): string | null {
  if (!session) return null
  return session.greeting[lang] ?? session.greeting[lang === 'ar' ? 'en' : 'ar']
}

// ---------- the visitor's token ----------

export const webchatTokenKey = (key: string): string => `trik.webchat.${key}`

export interface WebchatTokenStore {
  get(): string | null
  set(token: string): void
  clear(): void
  /** False when the browser refused storage (a third-party iframe): the visitor is remembered for this page only. */
  readonly persistent: boolean
}

/**
 * Keeps the visitor's token under a per-widget key. A browser that blocks storage inside a third-party iframe
 * throws on access or on write: then the token lives in memory, and the chat still works until the page is closed.
 * `storage` is a function because merely reading `window.localStorage` can throw.
 */
export function createWebchatTokenStore(key: string, storage: () => Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> | null | undefined): WebchatTokenStore {
  const name = webchatTokenKey(key)
  let memory: string | null = null
  let persistent = true
  const store = () => {
    try { return storage() ?? null } catch { return null }
  }
  return {
    get() {
      try {
        const s = store()
        if (!s) { persistent = false; return memory }
        const v = s.getItem(name)
        return typeof v === 'string' && v !== '' && v.length <= 300 ? v : memory
      } catch {
        persistent = false
        return memory
      }
    },
    set(token) {
      memory = token
      try {
        const s = store()
        if (!s) { persistent = false; return }
        s.setItem(name, token)
        persistent = true
      } catch {
        persistent = false
      }
    },
    clear() {
      memory = null
      try { store()?.removeItem(name) } catch { /* nothing was stored */ }
    },
    get persistent() { return persistent },
  }
}

// ---------- messages ----------

const byTime = (a: WebchatMessage, b: WebchatMessage): number => Date.parse(a.created_at) - Date.parse(b.created_at) || (a.id < b.id ? -1 : a.id > b.id ? 1 : 0)

/** Adds what arrived to what is shown: one row per id (the newer copy wins), oldest first. Returns `current` itself when nothing changed. */
export function mergeWebchatMessages(current: readonly WebchatMessage[], incoming: readonly WebchatMessage[]): WebchatMessage[] {
  if (incoming.length === 0) return current as WebchatMessage[]
  const map = new Map(current.map((m) => [m.id, m]))
  let changed = false
  for (const m of incoming) {
    const old = map.get(m.id)
    if (!old || old.text !== m.text || old.agent !== m.agent || old.created_at !== m.created_at || old.from !== m.from) {
      map.set(m.id, m)
      changed = true
    }
  }
  return changed ? [...map.values()].sort(byTime) : (current as WebchatMessage[])
}

/** The id to ask "what came after?" with: the newest message the API gave. */
export function lastWebchatId(messages: readonly WebchatMessage[]): string | null {
  return messages.at(-1)?.id ?? null
}

/** The ids in `incoming` that are new replies from the shop (what is announced and counted as unread). */
export function newWebchatReplies(current: readonly WebchatMessage[], incoming: readonly WebchatMessage[]): WebchatMessage[] {
  const known = new Set(current.map((m) => m.id))
  return incoming.filter((m) => m.from === 'business' && !known.has(m.id))
}

/**
 * A send has no idempotency key, so after a network failure nobody knows whether the message arrived. Before
 * sending it again, look for it: a visitor's message with the same text, written since (30 s of clock difference
 * allowed), that no other pending message has claimed.
 */
export function findWebchatEcho(messages: readonly WebchatMessage[], pending: Pick<WebchatPending, 'text' | 'at'>, claimed: ReadonlySet<string> = new Set()): WebchatMessage | null {
  const wanted = pending.text.trim()
  return messages.find((m) => m.from === 'visitor' && !claimed.has(m.id) && (m.text ?? '').trim() === wanted && Date.parse(m.created_at) >= pending.at - 30_000) ?? null
}

/** The local calendar day of a message, as `YYYY-MM-DD` (the day separators). */
export function webchatDayKey(iso: string): string {
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** `today`, `yesterday` or `date` for a day key, seen from `now`. */
export function webchatDayKind(key: string, now: Date = new Date()): 'today' | 'yesterday' | 'date' {
  if (key === webchatDayKey(now.toISOString())) return 'today'
  const y = new Date(now)
  y.setDate(y.getDate() - 1)
  return key === webchatDayKey(y.toISOString()) ? 'yesterday' : 'date'
}

export interface WebchatDay { day: string; messages: WebchatMessage[] }

/** The messages under their days, oldest first. */
export function webchatDays(messages: readonly WebchatMessage[]): WebchatDay[] {
  const groups: WebchatDay[] = []
  for (const m of messages) {
    const day = webchatDayKey(m.created_at)
    const last = groups.at(-1)
    if (last && last.day === day) last.messages.push(m)
    else groups.push({ day, messages: [m] })
  }
  return groups
}

// ---------- text limits ----------

export const WEBCHAT_MAX_TEXT = 2000
export const WEBCHAT_MAX_LINKS = 3

/** Characters as the API counts them (code points, not UTF-16 units: an emoji is one). */
export const webchatTextLength = (value: string): number => [...value.trim()].length

/** Links as the API counts them (`https?://` or `www.`). */
export const countWebchatLinks = (value: string): number => value.match(/https?:\/\/|www\./gi)?.length ?? 0

export type WebchatTextProblem = 'empty' | 'too-long' | 'too-many-links'

/** Why a text can't be sent, or null. The API checks the same (422): this only saves the visitor a round trip. */
export function checkWebchatText(value: string): WebchatTextProblem | null {
  if (value.trim() === '') return 'empty'
  if (webchatTextLength(value) > WEBCHAT_MAX_TEXT) return 'too-long'
  if (countWebchatLinks(value) > WEBCHAT_MAX_LINKS) return 'too-many-links'
  return null
}

/** How many characters are left, once the visitor is within 200 of the limit (else null: no counter). */
export function webchatCharactersLeft(value: string): number | null {
  const left = WEBCHAT_MAX_TEXT - webchatTextLength(value)
  return left <= 200 ? left : null
}

// ---------- failures ----------

/**
 * What a failed call means for the widget:
 * - `gone`: no such widget, turned off, the feature off or the workspace suspended (404 `webchat-not-found`)
 * - `origin`: this website may not use the widget (403 `origin-not-allowed`)
 * - `token`: the visitor's token is not accepted any more (401): start a new session
 * - `limited`: too many requests (429): wait `retryAfter` seconds
 * - `network`: no answer. The API sends no CORS headers with a 404 or a 403 to a site it does not allow, so the
 *   browser hides those answers: offline, blocked and "no such widget" can all look like this
 * - `server`: 5xx
 * - `invalid`: the API refused the request itself (422 and other 4xx)
 */
export type WebchatFailure = 'gone' | 'origin' | 'token' | 'limited' | 'network' | 'server' | 'invalid'

export function webchatFailureOf(problem: Pick<ApiProblem, 'status' | 'code'>): WebchatFailure {
  if (problem.status === 0) return 'network'
  if (problem.status === 404) return 'gone'
  if (problem.status === 401) return 'token'
  if (problem.status === 429) return 'limited'
  if (problem.status === 403) return problem.code === 'origin-not-allowed' ? 'origin' : 'gone'
  if (problem.status >= 500) return 'server'
  return 'invalid'
}

/** Why a message shows "Not sent". */
export type WebchatSendFailure = 'network' | 'limited' | 'links' | 'too-long' | 'refused'

/**
 * What to do with a message whose send failed:
 * - `renew`: the token was refused before anything was written: open a new session and send once more (safe)
 * - `stop`: the widget is gone or this site is not allowed: the whole chat changes state
 * - `fail`: show "Not sent" with the reason; the visitor decides to try again. Never resent automatically: a send has
 *   no idempotency key, and after a network failure the message may have arrived (see findWebchatEcho)
 */
export function webchatSendOutcome(problem: Pick<ApiProblem, 'status' | 'code'>, renewed: boolean): { action: 'renew' } | { action: 'stop'; failure: 'gone' | 'origin' } | { action: 'fail'; reason: WebchatSendFailure } {
  const failure = webchatFailureOf(problem)
  if (failure === 'token') return renewed ? { action: 'fail', reason: 'refused' } : { action: 'renew' }
  if (failure === 'gone' || failure === 'origin') return { action: 'stop', failure }
  if (failure === 'limited') return { action: 'fail', reason: 'limited' }
  if (failure === 'network' || failure === 'server') return { action: 'fail', reason: 'network' }
  if (problem.code === 'too-many-links') return { action: 'fail', reason: 'links' }
  return { action: 'fail', reason: 'refused' }
}

/** Seconds to wait after a 429. The header is readable only when the API exposes it; the visitor windows are a minute. */
export function webchatWaitSeconds(retryAfter: number | undefined, fallback = 30): number {
  return typeof retryAfter === 'number' && Number.isFinite(retryAfter) && retryAfter > 0 ? Math.min(Math.ceil(retryAfter), 3600) : fallback
}

// ---------- polling ----------

export interface WebchatPollState {
  /** The tab is visible. */
  visible: boolean
  /** Live updates are connected: the poll is only a safety net. */
  live: boolean
  /** Ms since the last message arrived or was sent, or since the chat opened. */
  quietFor: number
  /** Failed polls in a row. */
  failures: number
  /** Seconds a 429 asked for, if the last poll was refused. */
  retryAfter?: number
}

export const WEBCHAT_POLL = { active: 5_000, quiet: 10_000, idle: 20_000, hidden: 60_000, live: 60_000, max: 120_000 } as const

/**
 * Ms until the next `GET /messages`. Quick while the conversation is moving, slower as it goes quiet, slow when the
 * tab is hidden or live updates are on; failures double the wait (up to 2 minutes) and a 429 waits as long as asked.
 * The API allows 120 public requests a minute per IP, shared by every visitor behind it: never faster than 5 s.
 */
export function webchatPollDelay(s: WebchatPollState): number {
  let base: number
  if (s.live) base = WEBCHAT_POLL.live
  else if (!s.visible) base = WEBCHAT_POLL.hidden
  else if (s.quietFor < 60_000) base = WEBCHAT_POLL.active
  else if (s.quietFor < 5 * 60_000) base = WEBCHAT_POLL.quiet
  else base = WEBCHAT_POLL.idle
  const backedOff = Math.min(base * 2 ** Math.min(Math.max(s.failures, 0), 6), Math.max(base, WEBCHAT_POLL.max))
  const asked = s.retryAfter ? webchatWaitSeconds(s.retryAfter) * 1000 : 0
  return Math.max(backedOff, asked)
}

// ---------- the WhatsApp hand-off ----------

const WHATSAPP_HOSTS = new Set(['wa.me', 'api.whatsapp.com'])

/** The hand-off link, only when it really is `https://wa.me/…` or `https://api.whatsapp.com/…`; null otherwise (never opened). */
export function webchatWhatsappUrl(value: unknown): string | null {
  if (typeof value !== 'string' || value.length > 4096) return null
  let url: URL
  try { url = new URL(value) } catch { return null }
  if (url.protocol !== 'https:' || !WHATSAPP_HOSTS.has(url.hostname) || url.port !== '' || url.username !== '' || url.password !== '') return null
  return url.toString()
}

export function asWebchatHandoffUrl(body: unknown): string | null {
  const d = unwrap(body)
  return isObject(d) ? webchatWhatsappUrl(d.url) : null
}

// ---------- talking to the page that embeds the widget ----------

export const WEBCHAT_SOURCE = 'trik-webchat'
/** What the embedding page's loader says back (the widget is on screen again). */
export const WEBCHAT_HOST_SOURCE = 'trik-webchat-host'

export type WebchatParentMessage =
  | { source: typeof WEBCHAT_SOURCE; type: 'minimise' | 'close' }
  | { source: typeof WEBCHAT_SOURCE; type: 'unread'; count: number }

export function webchatParentMessage(type: 'minimise' | 'close'): WebchatParentMessage
export function webchatParentMessage(type: 'unread', count: number): WebchatParentMessage
export function webchatParentMessage(type: 'minimise' | 'close' | 'unread', count = 0): WebchatParentMessage {
  return type === 'unread' ? { source: WEBCHAT_SOURCE, type, count: Math.max(0, Math.min(99, Math.floor(count))) } : { source: WEBCHAT_SOURCE, type }
}

/**
 * The embedding page's origin: the browser's own list of ancestors where it has one (it cannot be forged and
 * survives a strict Referrer-Policy), else the origin of `document.referrer`. Null when neither says (then nothing
 * that carries data is posted).
 */
export function webchatParentOrigin(referrer: string | null | undefined, ancestors: ArrayLike<string> | null | undefined = null): string | null {
  for (const candidate of [ancestors && ancestors.length > 0 ? ancestors[0] : null, referrer]) {
    if (!candidate) continue
    try {
      const url = new URL(candidate)
      if (url.protocol === 'https:' || url.protocol === 'http:') return url.origin
    } catch { /* not a URL */ }
  }
  return null
}

/**
 * The `targetOrigin` for a message to the embedding page, or null: do not post. A message with data (`unread` and its
 * count) only goes to a known origin; `minimise` and `close` say nothing about the visitor, so without a known origin
 * they may go to whoever embeds the page (`*`), else the visitor could not close the chat.
 */
export function webchatPostTarget(message: WebchatParentMessage, origin: string | null): string | null {
  if (origin) return origin
  return message.type === 'unread' ? null : '*'
}

/** The embedding page saying "the chat is on screen again": only from the known origin, with the loader's own mark. */
export function isWebchatHostOpen(data: unknown, from: string, origin: string | null): boolean {
  return !!origin && from === origin && isObject(data) && data.source === WEBCHAT_HOST_SOURCE && data.type === 'open'
}
