import type { components } from '~/types/api'

type Settings = components['schemas']['WorkspaceSettings']

/**
 * The workspace's local formats (GET /workspace/settings, #92): its currency, for labels and amounts typed in the
 * app (orders keep the currency their store sent), and its time zone, for dates shown on the workspace's clock
 * (`formatDate(…, timeZone.value)`) and for date filters. EGP and Africa/Cairo until it loads, and when it cannot
 * be read: enough to show a page, never to read or write an amount (KWD has three decimals). A field for an amount in the
 * shop's currency is disabled until `currencyKnown`, with a `<CurrencyNotice />` near it. `refresh()` after saving the settings.
 */
export function useWorkspaceSettings() {
  const session = useSessionStore()
  const nuxtApp = useNuxtApp()
  const { data, refresh, status } = useAsyncData(
    () => `workspace-settings:${session.workspaceId}`,
    async () => {
      const key = `workspace-settings:${session.workspaceId}`
      try {
        return (await call(useApi().GET('/workspace/settings', { params: inWorkspace() }))).data ?? null
      } catch {
        return (nuxtApp.payload.data[key] as Settings | undefined) ?? null // a refresh that failed keeps what was read before
      }
    },
    // defer: every price and time on a page that asks shares one request (as in usePermissions)
    { watch: [() => session.workspaceId], dedupe: 'defer' },
  )
  return {
    currency: computed(() => data.value?.currency ?? 'EGP'),
    timeZone: computed(() => data.value?.timezone || 'Africa/Cairo'),
    /** Read from the API, not the default: only then may an amount be typed, or written as text in a field. */
    currencyKnown: computed(() => !!data.value?.currency),
    currencyFailed: computed(() => !data.value?.currency && (status.value === 'success' || status.value === 'error')),
    settings: data,
    status,
    refresh,
  }
}
