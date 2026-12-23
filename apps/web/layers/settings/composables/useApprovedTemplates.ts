import type { components } from '~/types/api'

export type ApprovedTemplate = components['schemas']['Template']

/**
 * The approved WhatsApp templates of one number, for the settings that send outside the 24-hour window (confirmation,
 * shipping updates, back-in-stock alerts). Without a number, or where the role may not read templates, it is empty.
 *
 *   const { templates, names, loading, failed } = useApprovedTemplates(() => draft.value?.number_id)
 */
export function useApprovedTemplates(number: () => string | null | undefined) {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { active } = useWhatsAppNumbers()
  /** The number asked for, else the first connected one (the API's own default). */
  const numberId = computed(() => number() || active.value[0]?.id || null)
  const { data, status } = useAsyncData(
    () => `approved-templates:${session.workspaceId}:${numberId.value}`,
    async () => {
      if (!numberId.value || !can('whatsapp.templates.view')) return { rows: [] as ApprovedTemplate[], failed: false }
      try {
        const res = await call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: numberId.value } } }))
        return { rows: (res.data ?? []).filter((tpl) => tpl.status?.toUpperCase() === 'APPROVED'), failed: false }
      } catch {
        return { rows: [] as ApprovedTemplate[], failed: true }
      }
    },
    { watch: [numberId, () => can('whatsapp.templates.view')] },
  )
  const templates = computed(() => data.value?.rows ?? [])
  return {
    numberId,
    templates,
    loading: computed(() => status.value === 'pending'),
    failed: computed(() => !!data.value?.failed),
    /** The list is this number's and complete: only then may a page say that a template is missing from it. */
    known: computed(() => status.value === 'success' && !!numberId.value && !data.value?.failed && can('whatsapp.templates.view')),
    /** Options for a select: the names (once each) in a language, and the saved name even when it isn't approved (any more). */
    options: (current: string | null | undefined, none: string, language?: string) => {
      const names = [...new Set(templates.value.filter((tpl) => !language || tpl.language === language).map((tpl) => tpl.name ?? '').filter(Boolean))]
      if (current && !names.includes(current)) names.unshift(current)
      return [{ value: '', label: none }, ...names.map((n) => ({ value: n, label: n }))]
    },
  }
}
