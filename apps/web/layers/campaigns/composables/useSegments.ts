import type { components } from '~/types/api'

export type Segment = components['schemas']['Segment']

/**
 * The workspace's dynamic segments (#75), for the campaign screens: who a campaign can go to. Empty where the `crm`
 * feature is off, or for someone who may not see segments: the segment controls then hide.
 */
export function useSegments() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { optIn } = useFeatures()
  const available = computed(() => optIn('crm') && can('contacts.segments.view'))
  const { data: segments } = useAsyncData(
    () => `campaign-segments:${session.workspaceId}`,
    async (): Promise<Segment[]> => {
      if (!session.workspaceId || !available.value) return []
      try {
        return (await call(useApi().GET('/crm/segments', { params: inWorkspace() }))).data ?? []
      } catch {
        return [] // the campaign can still go to everyone who agreed
      }
    },
    { watch: [() => session.workspaceId, available], default: () => [], dedupe: 'defer' },
  )
  const nameOf = (id?: string | null) => (id ? segments.value.find((s) => s.id === id)?.name ?? null : null)
  return { segments, available, nameOf }
}
