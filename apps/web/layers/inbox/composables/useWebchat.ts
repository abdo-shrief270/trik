/**
 * The website chat widget's connection to the public API (A15): the visitor's session, their messages, sending
 * with a "not sent" state, live updates over Centrifugo when the session gives a token, else polling that slows
 * down when the conversation is quiet or the tab is hidden. The rules are in `utils/webchat.ts` (pure, tested).
 *
 * It never touches the seller's session: plain `fetch` without cookies (`credentials: 'omit'`), not `useApi()`.
 *
 *   const chat = useWebchat(key, lang)
 *   chat.send(text, honeypot)   chat.retry(localId)   chat.discard(localId)   chat.handoff()
 */
import type { Centrifuge } from 'centrifuge'
import { ApiError, retryAfterSeconds, toProblem } from '../../../app/utils/problem'
import {
  asWebchatHandoffUrl, asWebchatLive, asWebchatMessage, asWebchatMessages, asWebchatSeen, asWebchatSession, checkWebchatText, createWebchatTokenStore, findWebchatEcho,
  isWidgetKey, lastWebchatId, mergeWebchatMessages, newerWebchatSeen, newWebchatReplies, webchatFailureOf, webchatGreeting, webchatPollDelay, webchatSeenId, webchatSendOutcome, webchatUrl,
  webchatWaitSeconds,
  type WebchatLang, type WebchatMessage, type WebchatPending, type WebchatSession,
} from '../utils/webchat'

/**
 * `loading`; `ready`; `unavailable` (no such widget, or it is off); `blocked` (this website may not use it);
 * `unreachable` (no answer although the device is online: see `WebchatFailure` `network`); `offline`; `busy` (the
 * API asked to wait before opening); `error` (the API failed).
 */
export type WebchatStatus = 'loading' | 'ready' | 'unavailable' | 'blocked' | 'unreachable' | 'offline' | 'busy' | 'error'

export type HandoffResult = { ok: true; url: string } | { ok: false; reason: 'unavailable' | 'limited' | 'network' }

const REQUEST_TIMEOUT = 15_000

export function useWebchat(key: string, lang: Ref<WebchatLang>) {
  const config = useRuntimeConfig().public
  const store = createWebchatTokenStore(key, () => window.localStorage)

  const status = ref<WebchatStatus>('loading')
  const session = shallowRef<WebchatSession | null>(null)
  const messages = shallowRef<WebchatMessage[]>([])
  const pending = ref<WebchatPending[]>([])
  const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine)
  const live = ref(false)
  /** Until when the API asked the visitor to wait (ms), or 0. */
  const limitedUntil = ref(0)
  /** The visitor's token was refused and a new chat began: what is on screen stays, new messages start afresh. */
  const renewed = ref(false)
  /** The newest reply from the shop that arrived while the widget was open (the page announces it once). */
  const lastReply = shallowRef<WebchatMessage | null>(null)
  /** The widget is minimised or closed in the embedding page: replies count as unread. */
  const away = ref(false)
  const unread = ref(0)

  const greeting = computed(() => webchatGreeting(session.value, lang.value))
  /** Whose chat it is, and the visitor's message that says "Seen". */
  const shop = computed(() => session.value?.shop ?? null)
  const seenUpTo = ref<string | null>(null)
  const seenId = computed(() => webchatSeenId(messages.value, seenUpTo.value))
  const whatsapp = computed(() => session.value?.whatsapp === true)

  let disposed = false
  let pollTimer: ReturnType<typeof setTimeout> | undefined
  let retryTimer: ReturnType<typeof setTimeout> | undefined
  let failures = 0
  let pollRetryAfter: number | undefined
  let lastActivity = Date.now()
  let client: Centrifuge | null = null
  let queue: Promise<void> = Promise.resolve()
  let renewing: Promise<void> | null = null
  /** Ids of messages already matched to something the visitor sent (see findWebchatEcho). */
  const claimed = new Set<string>()

  // ---------- requests ----------

  async function request(method: 'GET' | 'POST', path: 'session' | 'messages' | 'handoff', options: { body?: Record<string, unknown>; query?: Record<string, string | null> } = {}): Promise<unknown> {
    const headers: Record<string, string> = { Accept: 'application/json' }
    if (path !== 'session') {
      const token = store.get()
      if (!token) throw new ApiError({ status: 401, code: 'visitor-token-invalid' })
      headers['X-Visitor-Token'] = token
    }
    if (options.body) headers['Content-Type'] = 'application/json'
    let response: Response
    try {
      response = await fetch(webchatUrl(config.apiBase, key, path, options.query), {
        method,
        headers,
        body: options.body ? JSON.stringify(options.body) : undefined,
        credentials: 'omit',
        cache: 'no-store',
        signal: typeof AbortSignal !== 'undefined' && 'timeout' in AbortSignal ? AbortSignal.timeout(REQUEST_TIMEOUT) : undefined,
      })
    } catch {
      throw new ApiError(toProblem(0, null))
    }
    const body: unknown = await response.json().catch(() => null)
    if (!response.ok) {
      const problem = toProblem(response.status, body)
      problem.retryAfter ??= retryAfterSeconds(response.headers.get('Retry-After'))
      throw new ApiError(problem)
    }
    return body
  }

  const problemOf = (e: unknown) => (e instanceof ApiError ? e.problem : toProblem(0, null))

  /** Opens or resumes the visitor's chat. A token the API no longer accepts quietly becomes a new visitor. */
  async function openSession(): Promise<WebchatSession> {
    const token = store.get()
    const opened = asWebchatSession(await request('POST', 'session', { body: token ? { visitor_token: token } : {} }))
    if (!opened) throw new ApiError({ status: 502, code: 'server-error' })
    store.set(opened.visitor_token)
    session.value = opened
    return opened
  }

  // ---------- opening ----------

  async function open(): Promise<void> {
    clearTimeout(retryTimer)
    if (!isWidgetKey(key)) {
      status.value = 'unavailable'
      return
    }
    status.value = 'loading'
    try {
      const opened = await openSession()
      take(await request('GET', 'messages'), false)
      if (disposed) return
      status.value = 'ready'
      failures = 0
      lastActivity = Date.now()
      void connect(opened)
      schedule()
    } catch (e) {
      if (disposed) return
      const problem = problemOf(e)
      const failure = webchatFailureOf(problem)
      if (failure === 'gone') status.value = 'unavailable'
      else if (failure === 'origin') status.value = 'blocked'
      else if (failure === 'limited') {
        status.value = 'busy'
        limitedUntil.value = Date.now() + webchatWaitSeconds(problem.retryAfter) * 1000
        retryTimer = setTimeout(() => void open(), limitedUntil.value - Date.now() + 500)
      } else if (failure === 'network') status.value = online.value ? 'unreachable' : 'offline'
      else status.value = 'error'
    }
  }

  /** The widget stopped being usable while open (turned off, the workspace suspended, the site removed). */
  function stop(failure: 'gone' | 'origin') {
    status.value = failure === 'gone' ? 'unavailable' : 'blocked'
    clearTimeout(pollTimer)
    disconnect()
  }

  /** The token was refused: one new session for everyone waiting on it. */
  function renew(): Promise<void> {
    renewing ??= (async () => {
      try {
        store.clear()
        const opened = await openSession()
        renewed.value = true
        void connect(opened)
      } finally {
        renewing = null
      }
    })()
    return renewing
  }

  // ---------- messages ----------

  /** A messages answer: the messages, then how far the team has read. */
  function take(body: unknown, announce = true) {
    accept(asWebchatMessages(body), announce)
    seenUpTo.value = newerWebchatSeen(messages.value, seenUpTo.value, asWebchatSeen(body))
  }

  function accept(incoming: WebchatMessage[], announce = true) {
    if (incoming.length === 0) return
    const fresh = newWebchatReplies(messages.value, incoming)
    messages.value = mergeWebchatMessages(messages.value, incoming)
    if (fresh.length === 0 || !announce) return
    lastActivity = Date.now()
    lastReply.value = fresh.at(-1) ?? null
    if (away.value || document.visibilityState === 'hidden') unread.value += fresh.length
  }

  /** Asks for what came after the newest message on screen. Returns false when it failed. */
  async function refresh(renewedOnce = false): Promise<boolean> {
    try {
      take(await request('GET', 'messages', { query: { after: lastWebchatId(messages.value) } }))
      failures = 0
      pollRetryAfter = undefined
      return true
    } catch (e) {
      const problem = problemOf(e)
      const failure = webchatFailureOf(problem)
      if (failure === 'token' && !renewedOnce) {
        try {
          await renew()
          return await refresh(true)
        } catch {
          failures += 1
          return false
        }
      }
      if (failure === 'gone' || failure === 'origin') stop(failure)
      failures += 1
      pollRetryAfter = failure === 'limited' ? webchatWaitSeconds(problem.retryAfter) : undefined
      return false
    }
  }

  function schedule() {
    clearTimeout(pollTimer)
    if (disposed || status.value !== 'ready') return
    const delay = webchatPollDelay({ visible: document.visibilityState !== 'hidden', live: live.value, quietFor: Date.now() - lastActivity, failures, retryAfter: pollRetryAfter })
    pollTimer = setTimeout(async () => {
      if (online.value) await refresh()
      schedule()
    }, delay)
  }

  // ---------- sending ----------

  /** Queues a message. Returns false when the text can't be sent as it is (the page says why; the text stays). */
  function send(text: string, honeypot = ''): boolean {
    if (status.value !== 'ready' || checkWebchatText(text) !== null) return false
    const item: WebchatPending = { localId: `local-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`, text: text.trim(), at: Date.now(), state: 'sending' }
    pending.value.push(item)
    lastActivity = Date.now()
    enqueue(item.localId, honeypot)
    schedule()
    return true
  }

  // one at a time, so messages arrive in the order they were written
  function enqueue(localId: string, honeypot: string, lookFirst = false) {
    queue = queue.then(() => deliver(localId, honeypot, lookFirst)).catch(() => undefined)
  }

  const find = (localId: string) => pending.value.find((p) => p.localId === localId)
  const drop = (localId: string) => { pending.value = pending.value.filter((p) => p.localId !== localId) }

  async function deliver(localId: string, honeypot: string, lookFirst: boolean, renewedOnce = false): Promise<void> {
    const item = find(localId)
    if (!item) return
    if (lookFirst) {
      // the last try got no answer: it may have arrived all the same
      await refresh()
      const echo = findWebchatEcho(messages.value, item, claimed)
      if (echo) {
        claimed.add(echo.id)
        drop(localId)
        return
      }
    }
    try {
      const sent = asWebchatMessage(await request('POST', 'messages', { body: { text: item.text, website: honeypot } }))
      drop(localId)
      if (sent) {
        claimed.add(sent.id)
        messages.value = mergeWebchatMessages(messages.value, [sent])
      } else {
        await refresh()
      }
      lastActivity = Date.now()
    } catch (e) {
      const problem = problemOf(e)
      const outcome = webchatSendOutcome(problem, renewedOnce)
      if (outcome.action === 'renew') {
        try {
          await renew()
        } catch {
          fail(localId, 'network')
          return
        }
        return deliver(localId, honeypot, false, true)
      }
      if (outcome.action === 'stop') {
        fail(localId, 'refused')
        stop(outcome.failure)
        return
      }
      if (outcome.reason === 'limited') limitedUntil.value = Date.now() + webchatWaitSeconds(problem.retryAfter) * 1000
      fail(localId, outcome.reason)
    }
  }

  function fail(localId: string, reason: NonNullable<WebchatPending['reason']>) {
    const item = find(localId)
    if (item) Object.assign(item, { state: 'failed', reason })
  }

  /** Tries a "not sent" message again (after a network failure it first looks whether it arrived). */
  function retry(localId: string) {
    const item = find(localId)
    if (!item || item.state !== 'failed') return
    const lookFirst = item.reason === 'network'
    Object.assign(item, { state: 'sending', reason: undefined })
    enqueue(localId, '', lookFirst)
  }

  /** Removes a "not sent" message and gives its text back (the page puts it in the field). */
  function discard(localId: string): string | null {
    const item = find(localId)
    if (!item || item.state !== 'failed') return null
    drop(localId)
    return item.text
  }

  // ---------- continue in WhatsApp ----------

  async function handoff(renewedOnce = false): Promise<HandoffResult> {
    try {
      const url = asWebchatHandoffUrl(await request('POST', 'handoff', { body: { language: lang.value } }))
      // a link that is not WhatsApp's is never opened
      return url ? { ok: true, url } : { ok: false, reason: 'unavailable' }
    } catch (e) {
      const problem = problemOf(e)
      const failure = webchatFailureOf(problem)
      if (failure === 'token' && !renewedOnce) {
        try {
          await renew()
        } catch {
          return { ok: false, reason: 'network' }
        }
        return handoff(true)
      }
      if (failure === 'gone' || failure === 'origin') stop(failure)
      if (failure === 'limited') return { ok: false, reason: 'limited' }
      return { ok: false, reason: failure === 'network' || failure === 'server' ? 'network' : 'unavailable' }
    }
  }

  // ---------- live updates ----------

  function disconnect() {
    client?.disconnect()
    client = null
    live.value = false
  }

  async function connect(opened: WebchatSession) {
    disconnect()
    const url = config.centrifugoUrl
    if (!url || !opened.realtime) return
    let lib: typeof import('centrifuge')
    try {
      lib = await import('centrifuge')
    } catch {
      return // the chunk did not load: the poll carries on
    }
    if (disposed || client || session.value !== opened) return
    const { Centrifuge, UnauthorizedError } = lib
    const c = new Centrifuge(url, {
      // the session's token first; before it expires (10 minutes) a new one, from the same visitor's session
      token: opened.realtime.token,
      getToken: async () => {
        try {
          const next = await openSession()
          if (!next.realtime) throw new UnauthorizedError('realtime unavailable')
          return next.realtime.token
        } catch (e) {
          if (e instanceof ApiError && [401, 403, 404].includes(e.status)) throw new UnauthorizedError('realtime unavailable')
          throw e
        }
      },
    })
    c.on('connected', () => {
      live.value = true
      void refresh() // what was said while it was connecting
      schedule()
    })
    c.on('connecting', () => { live.value = false; schedule() })
    c.on('disconnected', () => { live.value = false; schedule() })
    c.on('subscribed', (ctx) => {
      if (ctx.wasRecovering && !ctx.recovered) void refresh()
    })
    c.on('publication', (ctx) => {
      const message = asWebchatLive(ctx.data)
      if (message) return accept([message])
      seenUpTo.value = newerWebchatSeen(messages.value, seenUpTo.value, asWebchatSeen(ctx.data))
    })
    client = c
    c.connect()
  }

  // ---------- the device ----------

  function onOnline() {
    online.value = true
    if (status.value === 'offline' || status.value === 'unreachable') void open()
    else if (status.value === 'ready') void refresh().then(schedule)
  }
  function onOffline() {
    online.value = false
  }
  function onVisibility() {
    if (status.value !== 'ready') return
    if (document.visibilityState !== 'hidden' && online.value) void refresh().then(schedule)
    else schedule()
  }

  /** The visitor is looking at the chat again. */
  function seen() {
    away.value = false
    unread.value = 0
  }

  onMounted(() => {
    window.addEventListener('online', onOnline)
    window.addEventListener('offline', onOffline)
    document.addEventListener('visibilitychange', onVisibility)
    void open()
  })
  onScopeDispose(() => {
    disposed = true
    clearTimeout(pollTimer)
    clearTimeout(retryTimer)
    disconnect()
    if (typeof window === 'undefined') return
    window.removeEventListener('online', onOnline)
    window.removeEventListener('offline', onOffline)
    document.removeEventListener('visibilitychange', onVisibility)
  })

  return { status, messages, pending, greeting, shop, seenId, whatsapp, online, live, limitedUntil, renewed, lastReply, away, unread, open, send, retry, discard, handoff, seen }
}
