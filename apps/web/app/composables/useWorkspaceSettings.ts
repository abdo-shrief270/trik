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
    // defer: every price and time on a page that asks shares one request (as in usePermissions)
    { watch: [() => session.workspaceId], dedupe: 'defer' },
  )
  return {
    currency: computed(() => data.value?.currency ?? 'EGP'),
    timeZone: computed(() => data.value?.timezone || 'Africa/Cairo'),
    /** Answered (or failed, then the defaults hold): a form that writes amounts as text waits for the currency. */
    loaded: computed(() => !!data.value || status.value === 'success' || status.value === 'error'),
    settings: data,
    status,
    refresh,
  }
}
