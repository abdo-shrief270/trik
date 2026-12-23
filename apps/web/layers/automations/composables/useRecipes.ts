import type { AutomationRecipe } from '../utils/automations'

/** The recipe library and the names of the approved templates it can use here (null for someone who may not see templates). */
export function useRecipes() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const allowed = computed(() => enabled('automations') && can('automations.automations.view'))
  const { data, error, refresh } = useAsyncData(
    () => `automation-recipes:${session.workspaceId}`,
    async (): Promise<{ recipes: AutomationRecipe[]; approved: string[] | null } | null> => {
      if (!session.workspaceId || !allowed.value) return null
      const [recipes, approved] = await Promise.all([
        call(useApi().GET('/automations/recipes', { params: inWorkspace() })).then((r) => r.data ?? []),
        can('whatsapp.templates.view')
          ? call(useApi().GET('/whatsapp/templates', { params: { ...inWorkspace(), query: { status: 'approved', per_page: 100 } } })).then((r) => (r.data ?? []).map((x) => x.name)).catch(() => null)
          : null,
      ])
      return { recipes, approved }
    },
    { watch: [() => session.workspaceId, allowed], default: () => null, dedupe: 'defer' },
  )
  return { recipes: computed(() => data.value?.recipes ?? null), approved: computed(() => (data.value?.approved ? new Set(data.value.approved) : null)), error, refresh }
}
