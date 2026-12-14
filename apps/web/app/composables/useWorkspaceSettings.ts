/**
 * The workspace's local formats (GET /workspace/settings): its currency, for labels and amounts typed in the app
 * (orders keep the currency their store sent). EGP until it loads, and when it cannot be read.
 */
export function useWorkspaceSettings() {
  const session = useSessionStore()
  const { data } = useAsyncData(
    () => `workspace-settings:${session.workspaceId}`,
    async () => {
      try {
        return (await call(useApi().GET('/workspace/settings', { params: inWorkspace() }))).data ?? null
      } catch {
        return null
      }
    },
    { watch: [() => session.workspaceId] },
  )
  return { currency: computed(() => data.value?.currency ?? 'EGP') }
}
