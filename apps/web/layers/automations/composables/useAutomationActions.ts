import { automationErrorKey, type Automation, type AutomationDetail } from '../utils/automations'

/**
 * The actions on an automation that the list, the side panel and the builder share: pause, resume, archive, install
 * a recipe, create a draft. An automation sends messages by itself, so starting it again (resume) asks first, and
 * archiving (which ends the runs still going) asks in red. Each returns the changed automation, or null when the
 * person said no or the API refused (the toast says why).
 */
export function useAutomationActions() {
  const { t, locale } = useI18n()
  const toast = useToast()
  const confirm = useConfirm()
  const list = useAutomations()
  const busy = ref<string | null>(null)

  /** The message of a failed call: our copy for the codes of this API, else the shared one. */
  function message(e: unknown): string {
    if (!(e instanceof ApiError)) return t('errors.generic')
    const own = automationErrorKey(e.code)
    return t(own && !(e.code === 'missing-permission' && !e.problem.extra?.permission) ? own : problemMessageKey(e.problem), { permission: String(e.problem.extra?.permission ?? '') })
  }
  async function run<T extends Automation>(id: string, request: () => Promise<{ data: T }>, done: string): Promise<T | null> {
    if (busy.value) return null
    busy.value = id
    try {
      const res = await request()
      list.patch(res.data)
      toast.success(done)
      return res.data
    } catch (e) {
      toast.error(message(e))
      return null
    } finally {
      busy.value = null
    }
  }
  const at = (id: string) => ({ ...inWorkspace(), path: { automation: id } })

  const pause = (a: Automation) => run(a.id, () => call(useApi().POST('/automations/{automation}/pause', { params: at(a.id) })), t('automations.toast.paused', { name: a.name }))
  async function resume(a: Automation) {
    if (!(await confirm({ title: t('automations.confirm.resume.title', { name: a.name }), body: t('automations.confirm.resume.body'), confirmLabel: t('automations.action.resume') }))) return null
    return run(a.id, () => call(useApi().POST('/automations/{automation}/resume', { params: at(a.id) })), t('automations.toast.resumed', { name: a.name }))
  }
  /** The On switch: an active one pauses, a paused one resumes. A draft has nothing to turn on yet. */
  const toggle = (a: Automation) => (a.status === 'active' ? pause(a) : a.status === 'paused' ? resume(a) : Promise.resolve(null))

  async function archive(a: Automation) {
    const body = a.live_runs > 0 ? t('automations.confirm.archive.bodyLive', { n: formatNumber(a.live_runs, locale.value) }) : t('automations.confirm.archive.body')
    if (!(await confirm({ title: t('automations.confirm.archive.title', { name: a.name }), body, confirmLabel: t('automations.action.archive'), tone: 'danger' }))) return null
    return run(a.id, () => call(useApi().DELETE('/automations/{automation}', { params: at(a.id) })), t('automations.toast.archived', { name: a.name }))
  }

  /** A recipe as a new draft, with its templates in the reader's language. */
  function install(key: string): Promise<AutomationDetail | null> {
    return run(`recipe:${key}`, () => call(useApi().POST('/automations/recipes/{key}/install', { params: { ...inWorkspace(), path: { key } }, body: { language: locale.value === 'en' ? 'en' : 'ar' } })), t('automations.toast.installed'))
  }
  return { busy, message, pause, resume, toggle, archive, install }
}
