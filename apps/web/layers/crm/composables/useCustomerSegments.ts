import type { Segment } from '../utils/segments'

/**
 * The workspace's segments (GET /crm/segments, at most 100), read once and shared by the side panel and the segments
 * page. Empty where the `crm` feature is off or the member may not see them.
 */
export function useCustomerSegments() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { view } = useFeatures()
  const allowed = computed(() => view('crm') === 'on' && can('contacts.segments.view'))
  const { data, error, status, refresh } = useAsyncData(
    () => `crm:segments:${session.workspaceId}`,
    async (): Promise<Segment[] | null> => (allowed.value ? (await call(useApi().GET('/crm/segments', { params: inWorkspace() }))).data ?? [] : null),
    { watch: [() => session.workspaceId, allowed], default: () => null, dedupe: 'defer' },
  )
  return {
    segments: computed(() => data.value ?? []),
    loaded: computed(() => data.value !== null),
    pending: computed(() => status.value === 'pending' || (allowed.value && data.value === null && !error.value)),
    error: computed(() => (error.value ? asApiError(error.value) : null)),
    allowed,
    reload: () => refresh({ dedupe: 'cancel' }),
    /** Put a saved segment in the list (by name, as the API sorts it) or take one out, without asking again. */
    put: (s: Segment) => (data.value = [...(data.value ?? []).filter((x) => x.id !== s.id), s].sort((a, b) => a.name.localeCompare(b.name))),
    drop: (id: string) => (data.value = (data.value ?? []).filter((x) => x.id !== id)),
  }
}

/** What useAsyncData kept of a failure (it wraps the error it caught) as the problem the screens read. */
export function asApiError(e: unknown): ApiError {
  if (e instanceof ApiError) return e
  const cause = (e as { cause?: unknown } | null)?.cause
  return cause instanceof ApiError ? cause : new ApiError(toProblem(0, null))
}
