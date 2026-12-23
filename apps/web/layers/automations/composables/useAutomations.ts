import type { operations } from '~/types/api'
import { automationError, type Automation, type AutomationDetail } from '../utils/automations'

export type AutomationNumbers = operations['automationsSummary']['responses'][200]['content']['application/json']['data'][number]

/** Every automation of the workspace that is not archived, in the order they answer (lowest priority number first). */
export function useAutomations() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const allowed = computed(() => enabled('automations') && can('automations.automations.view'))
  const { data: list, status, error, refresh } = useAsyncData(
    () => `automations:${session.workspaceId}`,
    async (): Promise<Automation[]> => (session.workspaceId && allowed.value ? all({ sort: 'priority' }) : []),
    { watch: [() => session.workspaceId, allowed], default: () => [], dedupe: 'defer' },
  )
  const loaded = computed(() => status.value === 'success' && allowed.value)
  /** After an action that answered with the automation: show it where it is, without asking for the list again. */
  function put(a: Automation) {
    list.value = a.status === 'archived' ? list.value.filter((x) => x.id !== a.id) : list.value.some((x) => x.id === a.id) ? list.value.map((x) => (x.id === a.id ? { ...x, ...a } : x)) : [...list.value, a]
  }
  return { list, status, error, loaded, allowed, refresh, put }
}

/** All pages of a list (at most 200 automations a workspace, archived ones aside). */
async function all(query: { sort?: 'priority' | 'newest'; status?: 'archived' }): Promise<Automation[]> {
  const out: Automation[] = []
  let cursor: string | undefined
  for (let i = 0; i < 10; i++) {
    const r = await call(useApi().GET('/automations', { params: { ...inWorkspace(), query: { ...query, per_page: 100, ...(cursor ? { cursor } : {}) } } }))
    out.push(...(r.data ?? []))
    cursor = r.meta?.next_cursor ?? undefined
    if (!cursor) break
  }
  return out
}
export const archivedAutomations = () => all({ status: 'archived', sort: 'newest' })

/** Turning on and off, archiving: each says what happens to customers already in the middle of it. `put` takes the answer. */
export function useAutomationActions(put: (a: AutomationDetail) => void) {
  const { t } = useI18n()
  const toast = useToast()
  const confirm = useConfirm()
  const busy = ref<string | null>(null)
  const failed = (e: unknown) => toast.error(e instanceof ApiError ? t(automationError(e.problem)) : t('errors.generic'))

  async function run(a: Automation, send: () => Promise<{ data: AutomationDetail }>, done: string): Promise<boolean> {
    if (busy.value) return false
    busy.value = a.id
    try {
      put((await send()).data)
      toast.success(done)
      return true
    } catch (e) {
      failed(e)
      return false
    } finally {
      busy.value = null
    }
  }
  const at = (a: Automation) => ({ params: { ...inWorkspace(), path: { automation: a.id } } })
  const pause = (a: Automation) => run(a, () => call(useApi().POST('/automations/{automation}/pause', at(a))), t('automations.toast.paused'))
  const resume = (a: Automation) => run(a, () => call(useApi().POST('/automations/{automation}/resume', at(a))), t('automations.toast.resumed'))
  async function archive(a: Automation): Promise<boolean> {
    if (busy.value) return false
    const ok = await confirm({ title: t('automations.archive.title', { name: a.name }), body: t('automations.archive.body'), confirmLabel: t('automations.archive.action'), tone: 'danger' })
    return ok && run(a, () => call(useApi().DELETE('/automations/{automation}', at(a))), t('automations.toast.archived'))
  }
  return { busy, pause, resume, archive, failed }
}
