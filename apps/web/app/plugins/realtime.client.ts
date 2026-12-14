/** Keeps one live-updates connection for the signed-in user and the workspace they're in (useRealtime.ts). */
export default defineNuxtPlugin(() => {
  const session = useSessionStore()
  watch(
    () => [session.user?.id ?? null, session.workspaceId] as const,
    ([userId, workspaceId]) => void connectRealtime(userId, workspaceId),
    { immediate: true },
  )
})
