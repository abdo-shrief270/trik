import type { components } from '~/types/api'

type OrgDetail = { id?: string; name?: string; role?: string | null; permissions?: string[] }
export type OrgMember = components['schemas']['OrganizationMember']
export type OrgTransfer = components['schemas']['WorkspaceTransfer']

/**
 * The organisation of the workspace on screen (#369), when the person is in its people list: its details, what they
 * may do in it (`may('organization.members.manage')`) and the header its endpoints take.
 */
export function useOrganisation() {
  const session = useSessionStore()
  const mine = computed(() => session.organizations.find((o) => o.id && o.id === session.workspace?.organization_id) ?? null)
  const params = () => ({ header: { 'X-Organization-Id': mine.value?.id ?? '' } })
  const { data: org, status, error, refresh } = useAsyncData(
    () => `organisation:${mine.value?.id ?? 'none'}`,
    async (): Promise<OrgDetail | null> => (mine.value?.id ? (await call(useApi().GET('/organization', { params: params() }))).data : null),
    { watch: [() => mine.value?.id] },
  )
  const may = (permission: string) => (org.value?.permissions ?? []).includes(permission)
  return { mine, org, status, error, refresh, params, may }
}
