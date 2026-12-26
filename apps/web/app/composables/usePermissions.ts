/**
 * What the signed-in member may do in the current workspace (GET /workspace/permissions). Used to hide
 * actions they can't take; the API still checks every request.
 *
 * Screens wait for it (the inbox shows no chat without it), so one lost answer must not last until a reload: it is asked
 * again a few times at once, then with a growing pause, as the list of features is.
 */
export function usePermissions() {
  const session = useSessionStore()
  let failures = 0
  let timer: ReturnType<typeof setTimeout> | undefined
  const { data, status, error, refresh } = useAsyncData(
    () => `permissions:${session.workspaceId}`,
    async () => {
      clearTimeout(timer)
      try {
        const res = await withRetry(() => call(useApi().GET('/workspace/permissions', { params: inWorkspace() })))
        failures = 0
        return new Set(res.data?.permissions ?? [])
      } catch (e) {
        if (import.meta.client && e instanceof ApiError && (isTransient(e) || e.status >= 500)) {
          timer = setTimeout(() => void refresh(), Math.max(featuresRetryDelay(failures++), e.problem.retryAfter ?? 0) * 1000)
        }
        throw e
      }
    },
    // defer: everything that asks shares one request (as in useFeatures)
    { watch: [() => session.workspaceId], default: () => new Set<string>(), dedupe: 'defer' },
  )
  onScopeDispose(() => clearTimeout(timer))

  /** `can('inbox.conversations.reply')`. Wildcards like `orders.*` are expanded by the API. */
  const can = (permission: string) => data.value.has(permission)

  return {
    can,
    loaded: computed(() => status.value === 'success'),
    /** Answered, or could not be read: then `can()` says no to everything, and only the API knows. */
    settled: computed(() => status.value === 'success' || status.value === 'error'),
    /** Why it could not be read, for a screen that can't do without it; `refresh()` asks again. */
    problem: computed(() => (status.value === 'error' ? apiProblem(error.value) : null)),
    refresh,
  }
}
