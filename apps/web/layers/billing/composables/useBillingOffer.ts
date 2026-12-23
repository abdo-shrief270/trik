import type { Plan, Usage } from '../utils/billing'

type Load = 'loading' | 'ok' | 'failed'

/** The plans this workspace can choose, in its own billing currency (GET /billing/offer), and this period's usage. */
export function useBillingOffer(ready: () => boolean) {
  const session = useSessionStore()
  const plans = ref<Plan[]>([])
  const plansState = ref<Load>('loading')
  async function loadPlans() {
    if (!ready()) return
    plansState.value = 'loading'
    try {
      plans.value = (await call(useApi().GET('/billing/offer', { params: inWorkspace() }))).data
      plansState.value = 'ok'
    } catch {
      plansState.value = 'failed'
    }
  }
  const usage = ref<Usage | null>(null)
  const usageState = ref<Load>('loading')
  async function loadUsage() {
    if (!ready()) return
    usageState.value = 'loading'
    try {
      usage.value = (await call(useApi().GET('/billing/usage', { params: inWorkspace() }))).data
      usageState.value = 'ok'
    } catch {
      usageState.value = 'failed'
    }
  }
  watch(() => [session.workspaceId, ready()], () => { usage.value = null; plans.value = []; void loadUsage(); void loadPlans() }, { immediate: true })
  return { plans, plansState, loadPlans, usage, usageState, loadUsage }
}
