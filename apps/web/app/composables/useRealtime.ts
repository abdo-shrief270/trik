/**
 * Live updates over Centrifugo (#98). One connection per browser tab, for the current workspace. The server picks
 * the channels in the token (POST /realtime/token): `user:{me}` (badges everywhere) and `inbox:{workspace}`
 * (conversations, orders, confirmations). Messages are hints to refetch, never the data itself.
 *
 * Pages listen with `onRealtime(handler)` and keep a slow poll only while `realtimeConnected` is false (not configured,
 * offline, or reconnecting). After a gap that history couldn't fill, listeners get `{ type: 'resync' }`.
 *
 * The client library is loaded on the first connection, not with the app: the sign-in pages never need it.
 */
import type { Centrifuge } from 'centrifuge'
import { asEvent, type RealtimeEvent } from '../utils/realtime'

type Handler = (event: RealtimeEvent) => void

const handlers = new Set<Handler>()
const connected = ref(false)
let client: Centrifuge | null = null
let current: string | null = null

/** Whether live updates are flowing (pages poll only while they aren't). */
export const realtimeConnected = readonly(connected)

/** Calls `handler` for every live update while the calling component (or scope) is alive. */
export function onRealtime(handler: Handler): void {
  handlers.add(handler)
  if (getCurrentScope()) onScopeDispose(() => handlers.delete(handler))
}

function emit(event: RealtimeEvent) {
  for (const h of handlers) {
    try {
      h(event)
    } catch (e) {
      console.error('realtime handler failed', e)
    }
  }
}

/** Connects for this user and workspace, or disconnects (null). Called by plugins/realtime.client.ts. */
export async function connectRealtime(userId: string | null, workspaceId: string | null): Promise<void> {
  const key = userId && workspaceId ? `${userId}:${workspaceId}` : null
  if (key === current) return
  client?.disconnect()
  client = null
  connected.value = false
  current = key
  if (!key || !workspaceId) return

  const url = useRuntimeConfig().public.centrifugoUrl
  if (!url) return
  const api = useApi()

  let lib: typeof import('centrifuge')
  try {
    lib = await import('centrifuge')
  } catch {
    // the chunk did not load (offline, a deploy in between): pages keep polling; the next sign-in or workspace
    // switch tries again
    if (current === key) current = null
    return
  }
  // signed out or switched workspace while the library was loading: that call owns the connection now
  if (current !== key) return
  const { Centrifuge, UnauthorizedError } = lib

  const c = new Centrifuge(url, {
    // asked on connect and before the token expires; a 401/403 (signed out, removed) or 503 (not configured) stops
    // reconnecting, anything else (offline) retries with backoff
    getToken: async () => {
      try {
        const res = await call(api.POST('/realtime/token', { params: { header: { 'X-Workspace-Id': workspaceId } } }), { quiet401: true })
        return res.data.token
      } catch (e) {
        if (e instanceof ApiError && [401, 403, 503].includes(e.status)) throw new UnauthorizedError('realtime unavailable')
        throw e
      }
    },
  })
  c.on('connected', () => (connected.value = true))
  c.on('connecting', () => (connected.value = false))
  c.on('disconnected', () => (connected.value = false))
  c.on('subscribed', (ctx) => {
    // reconnected after a gap the channel history couldn't fill: refetch what's on screen
    if (ctx.wasRecovering && !ctx.recovered) emit({ type: 'resync' })
  })
  c.on('publication', (ctx) => {
    const event = asEvent(ctx.data)
    if (event) emit(event)
  })
  client = c
  c.connect()
}
