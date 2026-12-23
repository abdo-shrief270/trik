import type { AutomationDetail, Stats, Version } from '../utils/automations'

/**
 * One automation with its draft (GET /automations/{id}), for the builder and the runs page. `state` says what the
 * page shows: the skeleton, the automation, "not found" (also what the API answers where the feature is off, and for
 * another workspace's id), or the error with its reference.
 */
export function useAutomation(id: () => string) {
  const session = useSessionStore()
  const automation = ref<AutomationDetail | null>(null)
  const state = ref<'loading' | 'ready' | 'not-found' | 'forbidden' | 'error'>('loading')
  const problem = ref<ApiProblem | null>(null)
  const versions = ref<Version[]>([])
  const stats = ref<Stats | null>(null)
  let seq = 0

  async function load() {
    const mine = ++seq
    if (automation.value?.id !== id()) automation.value = null
    state.value = automation.value ? 'ready' : 'loading'
    problem.value = null
    try {
      const res = await call(useApi().GET('/automations/{automation}', { params: { ...inWorkspace(), path: { automation: id() } } }))
      if (mine !== seq) return
      automation.value = res.data
      state.value = 'ready'
    } catch (e) {
      if (mine !== seq) return
      const p = e instanceof ApiError ? e.problem : toProblem(0, null)
      problem.value = p
      automation.value = null
      state.value = p.status === 404 || p.status === 422 ? 'not-found' : p.status === 403 ? 'forbidden' : 'error'
    }
  }
  /** The published versions, newest first (the last 100, with their definitions). Extra: a failure leaves the list empty. */
  async function loadVersions(): Promise<boolean> {
    try {
      const res = await call(useApi().GET('/automations/{automation}/versions', { params: { ...inWorkspace(), path: { automation: id() } } }))
      versions.value = res.data ?? []
      return true
    } catch {
      return false
    }
  }
  /** How far customers got, per step (GET /stats). Extra: the cards just show no numbers without it. */
  async function loadStats() {
    try {
      stats.value = (await call(useApi().GET('/automations/{automation}/stats', { params: { ...inWorkspace(), path: { automation: id() } } }))).data
    } catch {
      stats.value = null
    }
  }
  watch([id, () => session.workspaceId], () => { versions.value = []; stats.value = null; void load() }, { immediate: true })
  return { automation, state, problem, versions, stats, load, loadVersions, loadStats }
}
