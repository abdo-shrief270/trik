/**
 * The one live connection of a browser tab (Centrifugo), for the seller app and Trik HQ. The app says where and with which token
 * (`openLive`); its screens listen (`onLive`, or `useLive` for "this area changed"). The server alone picks the channels.
 *
 * What was missed is made up for: Centrifugo sends again what a short gap lost, and after a longer one (or on a channel it
 * keeps nothing of) every listener gets `{ type: 'resync' }` and reads again what it shows.
 */
import { getCurrentScope, onScopeDispose, readonly, ref } from 'vue'

/** What this file needs of the `centrifuge` package: each app brings its own copy, loaded on the first connection. */
interface Client {
  on: (event: string, handler: (ctx: { data?: unknown; recovered?: boolean }) => void) => unknown
  connect: () => void
  disconnect: () => void
  rpc: (method: string, data: unknown) => Promise<unknown>
}
interface Library {
  Centrifuge: new (url: string, options: { getToken: () => Promise<string>; timeout?: number }) => unknown
  UnauthorizedError: new (message: string) => Error
}
export interface LiveTarget {
  /** Who and where: another key is another connection. */
  key: string
  url: string
  token: () => Promise<string>
  /** Asking for a token failed for good (signed out, not configured), not just for now. */
  refused: (e: unknown) => boolean
  load: () => Promise<unknown>
}
/** Any message, as it came. `resync` is only made here. */
export type LiveMessage = { type: 'resync' } | { type: 'message'; data: unknown }
type Handler = (message: LiveMessage) => void

/** Away this long: say so (a reconnect of a second or two is nobody's business). */
const AWAY_MS = 10_000
/** A first connection that took longer than this: something may have happened since the page read its data. */
const SLOW_START_MS = 2_000
/** Refused for good: asked again now and then all the same, a deploy or an outage can answer that too. */
const REFUSED_MS = 300_000
/** Clocks stood still this long: the device slept. */
const SLEPT_MS = 20_000
const TICK_MS = 5_000
const TIMEOUT_CODE = 1

const handlers = new Set<Handler>()
const connected = ref(false)
const away = ref(false)
let target: LiveTarget | null = null
let client: Client | null = null
let awayTimer: ReturnType<typeof setTimeout> | undefined
let laterTimer: ReturnType<typeof setTimeout> | undefined
let watching = false

/** Whether live updates are flowing: screens poll only while they aren't. */
export const liveConnected = readonly(connected)
/** They should be flowing and have not been for a while: worth a quiet word on the screen. */
export const liveAway = readonly(away)

/** Calls `handler` for every message while the calling component (or scope) is alive. */
export function onLive(handler: Handler): void {
  handlers.add(handler)
  if (getCurrentScope()) onScopeDispose(() => handlers.delete(handler))
}

function emit(message: LiveMessage) {
  for (const h of [...handlers]) {
    try {
      h(message)
    } catch (e) {
      console.error('live handler failed', e)
    }
  }
}

function setConnected(on: boolean) {
  connected.value = on
  if (on) {
    clearTimeout(awayTimer)
    awayTimer = undefined
    away.value = false
  } else awayTimer ??= setTimeout(() => (away.value = true), AWAY_MS)
}

/** Connects for this target; the same key again changes nothing, null closes. */
export async function openLive(next: LiveTarget | null): Promise<void> {
  if (next?.key === target?.key) return
  close()
  target = next
  if (next) await start(next)
}

/** Another role or another set of channels: a new connection, with a new token. */
export async function renewLive(): Promise<void> {
  const same = target
  if (!same) return
  close()
  target = same
  await start(same, true)
}

function close() {
  client?.disconnect()
  client = null
  target = null
  clearTimeout(awayTimer)
  clearTimeout(laterTimer)
  awayTimer = undefined
  connected.value = false
  away.value = false
}

async function start(mine: LiveTarget, catchUp = false): Promise<void> {
  watch()
  setConnected(false)
  const began = Date.now()
  let lib: Library
  try {
    lib = await mine.load() as Library
  } catch {
    if (target === mine) later(mine) // offline, or a deploy in between: the screens poll until then
    return
  }
  // signed out or another workspace while the library was loading: that call owns the connection now
  if (target !== mine) return

  let refused = false
  const c = new lib.Centrifuge(mine.url, {
    timeout: 5_000,
    // asked on connect and before the token expires; refused for good stops, anything else tries again with a growing pause
    getToken: async () => {
      try {
        return await mine.token()
      } catch (e) {
        if (!mine.refused(e)) throw e
        refused = true
        throw new lib.UnauthorizedError('live updates are not available')
      }
    },
  }) as Client
  const ours = () => client === c
  let before = false
  let missed = false
  c.on('connected', () => {
    if (!ours()) return
    missed = before ? missed : catchUp || Date.now() - began > SLOW_START_MS
    before = true
    setConnected(true)
    // after the channels' own news ('subscribed' and what they kept, in this same turn)
    void Promise.resolve().then(() => {
      if (!ours() || !missed) return
      missed = false
      emit({ type: 'resync' })
    })
  })
  c.on('subscribed', (ctx) => {
    if (before && !ctx.recovered && reconnected) missed = true
  })
  let reconnected = false
  c.on('connecting', () => {
    if (!ours()) return
    reconnected = before
    setConnected(false)
  })
  c.on('disconnected', () => {
    if (!ours()) return
    setConnected(false)
    if (refused) {
      clearTimeout(awayTimer) // not set up here, or not for this person: nothing is broken
      awayTimer = undefined
      away.value = false
    }
    client = null
    later(mine)
  })
  c.on('publication', (ctx) => ours() && emit({ type: 'message', data: ctx.data }))
  client = c
  c.connect()
}

function later(mine: LiveTarget) {
  clearTimeout(laterTimer)
  laterTimer = setTimeout(() => {
    if (target === mine && !client) void start(mine, true)
  }, REFUSED_MS)
}

/**
 * After sleep a connection can look alive and be dead for half a minute. So whoever comes back to the page asks it something:
 * the server refuses the question, and that is an answer. No answer: a new connection, at once.
 */
async function knock() {
  const c = client
  const mine = target
  if (!c || !mine || !connected.value) return
  try {
    await c.rpc('alive', null)
  } catch (e) {
    if ((e as { code?: number } | null)?.code !== TIMEOUT_CODE || client !== c || target !== mine || !connected.value) return
    client = null
    c.disconnect()
    await start(mine, true)
  }
}

function watch() {
  if (watching || typeof document === 'undefined') return
  watching = true
  let last = Date.now()
  setInterval(() => {
    const slept = Date.now() - last > SLEPT_MS
    last = Date.now()
    if (slept && document.visibilityState === 'visible') void knock()
  }, TICK_MS)
  let hidden = 0
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState !== 'visible') hidden = Date.now()
    else if (Date.now() - hidden > SLEPT_MS) void knock()
  })
}
