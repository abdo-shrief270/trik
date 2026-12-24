/** Keeps one live-updates connection for the signed-in user and the workspace they're in (useRealtime.ts). */
export default defineNuxtPlugin(() => {
  const session = useSessionStore()
  // the token needs a confirmed email: until then the pages poll
  const confirmed = () => session.user?.email_verified !== false
  watch(
    () => [confirmed() ? session.user?.id ?? null : null, session.workspaceId] as const,
    ([userId, workspaceId]) => void connectRealtime(userId, workspaceId),
    { immediate: true },
  )
  // confirmed on another device or in another tab: what was refused until now is asked for
  watch(() => [session.user?.id, confirmed()] as const, ([id, now], [before, was]) => { if (id && id === before && now && !was) void refreshNuxtData() })
  // useApi asks for nothing while the session says "not confirmed": back from the inbox with the link, ask at once
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && session.user && !confirmed()) void session.load().catch(() => {})
  })
})
