import type { components } from '~/types/api'
import { openTotals } from '../utils/deals'

export type Pipeline = components['schemas']['Pipeline']

/** The sales pipeline: its stages with their totals, and the lost reasons. Shared by the side panel and the deals page. */
export function usePipeline() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { view } = useFeatures()
  const allowed = computed(() => view('crm') === 'on' && can('contacts.deals.view'))
  const { data, error, status, refresh } = useAsyncData(
    () => `crm:pipeline:${session.workspaceId}`,
    async (): Promise<Pipeline | null> => (allowed.value ? (await call(useApi().GET('/crm/pipeline', { params: inWorkspace() }))).data : null),
    { watch: [() => session.workspaceId, allowed], default: () => null, dedupe: 'defer' },
  )
  return {
    pipeline: data,
    stages: computed(() => [...(data.value?.stages ?? [])].sort((a, b) => a.position - b.position)),
    reasons: computed(() => (data.value?.lost_reasons ?? []).filter((r) => !r.archived)),
    allReasons: computed(() => data.value?.lost_reasons ?? []),
    openDeals: computed(() => (data.value ? openTotals(data.value.stages) : null)),
    pending: computed(() => status.value === 'pending' || (allowed.value && data.value === null && !error.value)),
    error: computed(() => (error.value ? asApiError(error.value) : null)),
    allowed,
    reload: () => refresh({ dedupe: 'cancel' }),
    set: (p: Pipeline) => (data.value = p),
  }
}
