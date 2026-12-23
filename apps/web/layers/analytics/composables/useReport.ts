import type { WatchSource } from 'vue'

/**
 * One report request with what a page needs around it: the numbers, whether they are being asked for again (the last
 * ones stay on screen), and the failure as an ApiError. Asked again when the workspace or a source in `watch` changes.
 *
 *   const report = useReport('funnel', () => useApi().GET('/analytics/funnel', { … }), [key])
 *   <ReportBody :report="report">…</ReportBody>
 */
export function useReport<T>(name: string, ask: () => Promise<{ data?: { data: T }; error?: unknown; response: Response }>, sources: WatchSource[] = []) {
  const session = useSessionStore()
  const { data, status, error, refresh } = useAsyncData(`report-${name}`, async (): Promise<{ workspace: string | null; body: T }> => {
    const workspace = session.workspaceId
    return { workspace, body: (await call(ask())).data }
  }, { watch: [() => session.workspaceId, ...sources] })
  return {
    // another workspace's numbers never stay on screen while the new ones load
    data: computed<T | null>(() => (data.value && data.value.workspace === session.workspaceId ? (data.value.body as T) : null)),
    pending: computed(() => status.value === 'pending' || status.value === 'idle'),
    failed: computed(() => status.value === 'error'),
    error: computed<ApiError | null>(() => {
      const e: unknown = error.value?.cause ?? error.value
      return e instanceof ApiError ? e : null
    }),
    refresh: () => refresh(),
  }
}

/**
 * A second request that only adds to a page (the period before, a side card). `on` says whether to ask at all: a feature that
 * is off, a missing permission or "no comparison". A failure is null: the page goes on without that part.
 * While it is asked again its answer is null, so numbers of two periods never stand side by side; `keep` leaves the last
 * one in place instead (a list that is only refreshed: names, accounts).
 */
export function useReportExtra<T>(name: string, on: () => boolean, ask: () => Promise<{ data?: T; error?: unknown; response: Response }>, sources: WatchSource[] = [], keep = false) {
  const session = useSessionStore()
  const { data, status } = useAsyncData(`report-extra-${name}`, async (): Promise<{ workspace: string | null; body: T } | null> => {
    const workspace = session.workspaceId
    if (!on()) return null
    try {
      return { workspace, body: await call(ask()) }
    } catch {
      return null
    }
  }, { watch: [() => session.workspaceId, on, ...sources], default: () => null })
  return {
    data: computed<T | null>(() => (data.value && data.value.workspace === session.workspaceId && (keep || status.value !== 'pending') ? (data.value.body as T) : null)),
    pending: computed(() => status.value === 'pending' || status.value === 'idle'),
  }
}
