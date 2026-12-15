import type { ShellFeature } from '~/utils/shell'

/**
 * Which features are on in the current workspace (GET /workspace/features, #32), loaded next to the permissions
 * when a workspace is entered. The one place the app asks: navigation, settings sections and pages all use it.
 *
 *   const { enabled, loaded } = useFeatures()
 *   enabled('campaigns')
 *
 * Until the list arrives only the core features count as on, so nothing appears and then fails. When it cannot be
 * read, it is asked again (a few quick tries, then with a growing pause) and the last list read for this workspace
 * (sessionStorage) stays in use, so Stores, Risk and Campaigns do not disappear until a reload. The pages still
 * handle the API's 404 for a feature that was turned off a moment ago.
 */
export function useFeatures() {
  const session = useSessionStore()
  const store = () => (import.meta.client ? sessionStorage : null)
  let failures = 0
  let timer: ReturnType<typeof setTimeout> | undefined
  const { data, status, refresh } = useAsyncData(
    () => `features:${session.workspaceId}`,
    async (): Promise<Record<string, boolean> | null> => {
      const id = session.workspaceId
      if (!id) return null
      clearTimeout(timer)
      try {
        const features = (await withRetry(async () => (await call(useApi().GET('/workspace/features', { params: inWorkspace() }))).data.features, [1500, 4000, 8000]))
        failures = 0
        cacheFeatures(store(), id, features)
        return features
      } catch {
        if (import.meta.client) timer = setTimeout(() => void refresh(), featuresRetryDelay(failures++) * 1000)
        return readCachedFeatures(store(), id)
      }
    },
    { watch: [() => session.workspaceId], default: () => null },
  )
  onScopeDispose(() => clearTimeout(timer))

  const enabled = (feature: ShellFeature) => featureEnabled(data.value, feature)
  /** An opt-in feature (`whatsapp_onboarding`): on only when the list says so. */
  const optIn = (feature: string) => optInEnabled(data.value, feature)
  /** The first answer has not arrived yet (opt-in screens wait for it instead of showing the old one first). */
  const pending = computed(() => (status.value === 'pending' || status.value === 'idle') && data.value === null)
  return { enabled, optIn, pending, loaded: computed(() => status.value === 'success' && data.value !== null) }
}
