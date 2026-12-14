/**
 * The workspace's local formats (GET /workspace/settings, #92): its currency, for labels and amounts typed in the
 * app (orders keep the currency their store sent), and its time zone, for dates shown on the workspace's clock
 * (`formatDate(…, timeZone.value)`) and for date filters. EGP and Africa/Cairo until it loads, and when it cannot
 * be read. `refresh()` after saving the settings.
 */
export function useWorkspaceSettings() {
  const session = useSessionStore()
  const { data, refresh, status } = useAsyncData(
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
  return {
    currency: computed(() => data.value?.currency ?? 'EGP'),
    timeZone: computed(() => data.value?.timezone || 'Africa/Cairo'),
    settings: data,
    status,
    refresh,
  }
}
