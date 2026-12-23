import type { components } from '~/types/api'

type Agent = components['schemas']['Agent']

/**
 * The people who answer customers (GET /team/agents, #86), for names, roles, teams and shifts beside supervision's own
 * numbers. Needs `workspace.members.view`; without it names come from the numbers themselves.
 */
export function useTeamPeople(sources: Parameters<typeof useReportExtra>[3] = []) {
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const { t } = useI18n()
  const list = useReportExtra('team-people', () => can('workspace.members.view') && enabled('inbox'), () => useApi().GET('/team/agents', { params: inWorkspace() }), sources, true)
  const people = computed<Agent[]>(() => list.data.value?.data ?? [])
  const byId = (id?: string | null) => people.value.find((p) => p.user_id === id) ?? null
  const nameOf = (id?: string | null, name?: string | null) => name ?? byId(id)?.name ?? t('reports.agents.unnamed')
  const roleOf = (id?: string | null, role?: string | null) => { const r = role ?? byId(id)?.role; return r ? t(`roles.${r}`, r) : '' }
  return { people, byId, nameOf, roleOf }
}
