import type { ShellFeature } from '~/utils/shell'

/**
 * Which rolled-out-per-workspace features are on in the current workspace. The seller API has no list of flags: an
 * endpoint of a feature that is off answers 404, so each feature is probed once per workspace with its cheapest
 * read (and only when the member may use it at all). Used to hide navigation; the pages still handle the 404.
 *
 *   const { enabled } = useFeatures()
 *   enabled('campaigns')
 */
export function useFeatures() {
  const session = useSessionStore()
  const { can, loaded } = usePermissions()
  const mayCampaigns = computed(() => loaded.value && can('campaigns.campaigns.view'))

  const { data } = useAsyncData(
    () => `features:${session.workspaceId}`,
    async (): Promise<Record<ShellFeature, boolean>> => {
      if (!session.workspaceId || !mayCampaigns.value) return { campaigns: false }
      // a 404 here is an answer, not a problem: keep it out of the "last problem" a support request carries
      const before = { ...lastProblem }
      const res = await useApi().GET('/campaigns', { params: { ...inWorkspace(), query: { per_page: 1 } } }).catch(() => null)
      Object.assign(lastProblem, before)
      return { campaigns: featureFromProbe(res?.response.status ?? 0) }
    },
    { watch: [() => session.workspaceId, mayCampaigns], default: () => ({ campaigns: false }) },
  )

  const enabled = (feature: ShellFeature) => data.value[feature]
  return { enabled }
}
