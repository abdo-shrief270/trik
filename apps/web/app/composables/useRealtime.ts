/**
 * Live updates over Centrifugo (#98). One connection per browser tab, for the current workspace. The server picks
 * the channels in the token (POST /realtime/token): `user:{me}` (badges everywhere), `inbox:{workspace}` (conversations,
 * orders, confirmations), and `workspace:…` ("this area changed": announcements, features, and the parts of the shop this
 * person's role can see). Messages are hints to refetch, never the data itself.
 *
 * Pages listen with `useLive('campaigns', refresh)` for an area, or with `onRealtime(handler)` for one event, and keep a
 * slow poll only while `realtimeConnected` is false (not configured, offline, or reconnecting). After a gap that history
 * couldn't fill, listeners get `{ type: 'resync' }`. The connection itself is layers/ui/composables/useLiveConnection.ts.
 */
import { asEvent, type RealtimeEvent } from '../utils/realtime'

type Handler = (event: RealtimeEvent) => void

/** Whether live updates are flowing (pages poll only while they aren't). */
export const realtimeConnected = liveConnected

/** Calls `handler` for every live update while the calling component (or scope) is alive. */
export function onRealtime(handler: Handler): void {
  onLive((m) => {
    const event = m.type === 'resync' ? m : asEvent(m.data)
    if (event) handler(event)
  })
}

/** Connects for this user and workspace, or disconnects (null). Called by plugins/realtime.client.ts. */
export async function connectRealtime(userId: string | null, workspaceId: string | null): Promise<void> {
  const url = useRuntimeConfig().public.centrifugoUrl
  if (!userId || !workspaceId || !url) return openLive(null)
  const api = useApi()
  return openLive({
    key: `${userId}:${workspaceId}`,
    url,
    token: async () => (await call(api.POST('/realtime/token', { params: { header: { 'X-Workspace-Id': workspaceId } } }), { quiet401: true })).data.token,
    // signed out, removed, suspended, or not configured here; anything else (offline, a server that is being replaced) is tried again
    refused: (e) => e instanceof ApiError && ([401, 403, 423].includes(e.status) || e.code === 'realtime-unavailable'),
    // loaded on the first connection, not with the app: the sign-in pages never need it
    load: () => import('centrifuge'),
  })
}
