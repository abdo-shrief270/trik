import type { components } from '~/types/api'

type Branch = components['schemas']['Branch']
/** The workspace's branches (#291), for a name beside an order, the list's filter and the reports. Empty where the feature is off. */
export function useBranches() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const on = computed(() => enabled('branches') && can('workspace.branches.view'))
  const { data, pending, error, refresh } = useAsyncData(() => `branches:${session.workspaceId}`, async () => (on.value ? (await call(useApi().GET('/team/branches', { params: inWorkspace() }))).data ?? [] : []), { default: (): Branch[] => [], watch: [() => session.workspaceId, on] })
  const nameOf = (id?: string | null) => (id ? data.value.find((b) => b.id === id)?.name ?? null : null)
  return { on, branches: data, pending, error, refresh, nameOf }
}
/** Names of districts, asked for one governorate at a time. */
export function useDistrictNames() {
  const { locale } = useI18n()
  const lists = useState<Record<string, components['schemas']['District'][]>>('district-names', () => ({}))
  async function load(regions: readonly string[]) {
    await Promise.all(regions.filter((r) => r && !lists.value[r]).map(async (governorate) => {
      try { const d = (await call(useApi().GET('/addresses/districts', { params: { query: { governorate } } }))).data ?? []; lists.value = { ...lists.value, [governorate]: d } } catch { /* the codes show */ }
    }))
  }
  const label = (d: components['schemas']['District']) => (locale.value === 'ar' ? d.name_ar : d.name_en) ?? d.code ?? ''
  const optionsOf = (region: string) => (lists.value[region] ?? []).map((d) => ({ value: d.code ?? '', label: label(d) }))
  const nameOf = (code: string) => optionsOf(code.slice(0, code.indexOf('.'))).find((o) => o.value === code)?.label ?? code
  return { load, optionsOf, nameOf }
}
