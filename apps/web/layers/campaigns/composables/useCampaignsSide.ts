import type { components } from '~/types/api'

type Segment = components['schemas']['Segment']
type ConsentSummary = NonNullable<Awaited<ReturnType<typeof fetchSummary>>>

async function fetchSummary() {
  return (await call(useApi().GET('/contacts/consent/summary', { params: inWorkspace() }))).data ?? null
}

/**
 * What the Campaigns side panel and the consent page share: the workspace's consent summary (who opted in, who
 * opted out, the latest changes) and its dynamic segments. Each is asked once per workspace however many
 * components use it, only by someone who may see it, and is simply absent when it cannot be read (the panel then
 * shows its links without numbers). Segments need the `crm` feature.
 */
export function useCampaignsSide() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { view, loaded } = useFeatures()

  const maySummary = computed(() => can('contacts.consent.view'))
  const summary = useAsyncData(
    () => `campaigns-consent-summary:${session.workspaceId}`,
    async (): Promise<{ data: ConsentSummary | null; failed: boolean }> => {
      if (!session.workspaceId || !maySummary.value) return { data: null, failed: false }
      try {
        return { data: await fetchSummary(), failed: false }
      } catch (e) {
        // 404: Campaigns is off here; the page says so itself
        return { data: null, failed: !(e instanceof ApiError && e.status === 404) }
      }
    },
    { watch: [() => session.workspaceId, maySummary], default: () => ({ data: null, failed: false }), dedupe: 'defer' },
  )

  const maySegments = computed(() => loaded.value && view('crm') === 'on' && can('contacts.segments.view'))
  const segments = useAsyncData(
    () => `campaigns-segments:${session.workspaceId}`,
    async (): Promise<Segment[]> => {
      if (!session.workspaceId || !maySegments.value) return []
      try {
        return (await call(useApi().GET('/crm/segments', { params: inWorkspace() }))).data ?? []
      } catch {
        return []
      }
    },
    { watch: [() => session.workspaceId, maySegments], default: () => [], dedupe: 'defer' },
  )

  return {
    summary: computed(() => summary.data.value.data),
    summaryFailed: computed(() => summary.data.value.failed),
    summaryPending: computed(() => summary.status.value === 'pending' || summary.status.value === 'idle'),
    refreshSummary: () => summary.refresh(),
    marketing: computed(() => summary.data.value.data?.purposes.find((p) => p.purpose === 'marketing') ?? null),
    segments: computed(() => segments.data.value),
    maySegments,
    segmentName: (id?: string | null) => (id ? segments.data.value.find((s) => s.id === id)?.name ?? null : null),
  }
}
