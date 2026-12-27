import type { Plan, Usage } from '../utils/billing'

type Load = 'loading' | 'ok' | 'failed'

/** The plans this workspace can choose, in its own billing currency (GET /billing/offer), and this period's usage. */
export function useBillingOffer(ready: () => boolean) {
  const session = useSessionStore()
  const plans = ref<Plan[]>([])
  const plansState = ref<Load>('loading')
  async function loadPlans() {
    if (!ready()) return
    const ws = session.workspaceId
    if (!plans.value.length) plansState.value = 'loading'
    try {
      const { data } = await call(useApi().GET('/billing/offer', { params: inWorkspace() }))
      if (ws !== session.workspaceId) return // another workspace's prices, maybe in another currency
      plans.value = data
      plansState.value = 'ok'
    } catch {
      if (ws === session.workspaceId && !plans.value.length) plansState.value = 'failed'
    }
  }
  const usage = ref<Usage | null>(null)
  const usageState = ref<Load>('loading')
  async function loadUsage() {
    if (!ready()) return
    const ws = session.workspaceId
    if (!usage.value) usageState.value = 'loading'
    try {
      const { data } = await call(useApi().GET('/billing/usage', { params: inWorkspace() }))
      if (ws !== session.workspaceId) return
      usage.value = data
      usageState.value = 'ok'
    } catch {
      if (ws === session.workspaceId && !usage.value) usageState.value = 'failed'
    }
  }
  watch(() => [session.workspaceId, ready()], () => { usage.value = null; plans.value = []; void loadUsage(); void loadPlans() }, { immediate: true })
  useLive('billing', () => Promise.all([loadUsage(), loadPlans()]), { gap: 5_000 })
  return { plans, plansState, loadPlans, usage, usageState, loadUsage }
}
