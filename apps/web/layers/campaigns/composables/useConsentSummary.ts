import type { operations } from '~/types/api'

export type ConsentSummary = operations['consentSummary']['responses'][200]['content']['application/json']['data']

/**
 * How many customers agreed, refused or were never asked (GET /contacts/consent/summary, W33), shared by the consent
 * page and the campaign screens' side panel. Null while loading, where it cannot be read, or without the permission.
 */
export function useConsentSummary() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const allowed = computed(() => enabled('campaigns') && can('contacts.consent.view'))
  const { data: summary, status, refresh } = useAsyncData(
    () => `consent-summary:${session.workspaceId}`,
    async (): Promise<ConsentSummary | null> => (session.workspaceId && allowed.value ? (await call(useApi().GET('/contacts/consent/summary', { params: inWorkspace() }))).data : null),
    { watch: [() => session.workspaceId, allowed], default: () => null, dedupe: 'defer' },
  )
  const marketing = computed(() => summary.value?.purposes.find((p) => p.purpose === 'marketing') ?? null)
  return { summary, marketing, status, refresh, allowed }
}
