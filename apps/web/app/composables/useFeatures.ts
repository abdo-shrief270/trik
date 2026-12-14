import type { ShellFeature } from '~/utils/shell'

/**
 * Which features are on in the current workspace (GET /workspace/features, #32), loaded next to the permissions
 * when a workspace is entered. The one place the app asks: navigation, settings sections and pages all use it.
 *
 *   const { enabled, loaded } = useFeatures()
 *   enabled('campaigns')
 *
 * Until the list arrives (and when it cannot be read) only the core features count as on, so nothing appears and
 * then fails; the pages still handle the API's 404 for a feature that was turned off a moment ago.
 */
export function useFeatures() {
  const session = useSessionStore()
  const { data, status } = useAsyncData(
    () => `features:${session.workspaceId}`,
    async (): Promise<Record<string, boolean> | null> => {
      if (!session.workspaceId) return null
      try {
        return (await call(useApi().GET('/workspace/features', { params: inWorkspace() }))).data.features
      } catch {
        return null
      }
    },
    { watch: [() => session.workspaceId], default: () => null },
  )

  const enabled = (feature: ShellFeature) => featureEnabled(data.value, feature)
  return { enabled, loaded: computed(() => status.value === 'success' && data.value !== null) }
}
