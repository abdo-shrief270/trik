/**
 * Trik HQ's live updates (mounted once, in the layout): one connection for whoever is signed in, with a channel per area their role
 * can see (POST /admin/realtime/token). A message only says "this area changed"; pages listen with `useLive('desk', refresh)`.
 * The numbers in the menu follow here.
 */

/** The state of the machines, read again on any page: the server tells of an alert that changes, not of a watch that has stopped. A row an open screen adds to the audit log every quarter of an hour. */
export const HEALTH_AGAIN_MS = 300_000

export function useHqLive() {
  const { staff, token } = useAdminSession()
  const { load } = useHqCounts()
  const url = useRuntimeConfig().public.centrifugoUrl
  watch(() => (staff.value && token.value && url ? `${staff.value.id}:${staff.value.role}` : null), (key) => void openLive(key === null
    ? null
    : {
        key,
        url,
        token: async () => (await adminCall(() => useAdminApi().POST('/admin/realtime/token'))).data.token,
        // signed out, or not configured here; anything else (offline, a deploy) is tried again
        refused: (e) => e instanceof ApiError && [401, 403, 404, 503].includes(e.status),
        load: () => import('centrifuge'),
      }), { immediate: true })
  onScopeDispose(() => void openLive(null))

  useLive('desk', () => load(['desk']), { gap: 5_000, poll: 0 })
  useLive('health', () => load(['alerts']), { gap: 30_000, poll: 0, every: HEALTH_AGAIN_MS })
  useLive('features', () => load(['releases']), { gap: 5_000, poll: 0 })
  useLive('workspaces', () => load(['workspaces']), { gap: 30_000, poll: 0 })
}
