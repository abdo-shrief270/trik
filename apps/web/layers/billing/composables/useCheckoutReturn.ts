import type { components } from '~/types/api'
import { CHECKOUT_ASKS, checkoutAskDelay } from '../utils/billing'

type Payment = components['schemas']['BillingPayment']
const PAYMENT = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

/**
 * Back from a checkout (`/settings/billing?payment=<id>`): was it really paid? Only GET /billing/payments/{payment} says,
 * from the gateway's signed event; nothing else in the address counts. A pending payment is asked for again, further and
 * further apart, until it is decided or about ten minutes went by (`stopped`: `check()` starts again). `state`:
 *
 * - `checking`: no answer yet; `slow` once that has taken a while;
 * - `paid`, `failed`: decided (`paid` calls `onPaid`);
 * - `unknown`: this workspace has no such payment, or this person may not see it;
 * - null: nobody came back from a checkout.
 */
export function useCheckoutReturn(onPaid: () => void) {
  const route = useRoute()
  const session = useSessionStore()
  const id = computed(() => (typeof route.query.payment === 'string' && PAYMENT.test(route.query.payment) ? route.query.payment : null))
  const payment = ref<Payment | null>(null)
  const state = ref<'checking' | 'paid' | 'failed' | 'unknown' | null>(null)
  const slow = ref(false)
  const stopped = ref(false)
  let timer: ReturnType<typeof setTimeout> | undefined
  let turn = 0

  async function ask(tries = 0): Promise<void> {
    clearTimeout(timer)
    const mine = ++turn
    const [asked, workspace] = [id.value, session.workspaceId]
    if (!asked || !workspace) return void (state.value = null)
    let wait = checkoutAskDelay(tries)
    try {
      const answer = (await call(useApi().GET('/billing/payments/{payment}', { params: { ...inWorkspace(), path: { payment: asked } } }))).data
      if (mine !== turn) return
      payment.value = answer
      if (answer.status !== 'pending') {
        state.value = answer.status
        if (answer.status === 'paid') onPaid()
        return
      }
    } catch (e) {
      if (mine !== turn) return
      // refused for good; a network or server hiccup is asked again
      if (e instanceof ApiError && e.status >= 400 && e.status < 500 && e.status !== 429) return void (state.value = 'unknown')
      if (e instanceof ApiError && e.problem.retryAfter !== undefined) wait = Math.max(wait, e.problem.retryAfter * 1000)
    }
    slow.value = tries >= 6
    if (tries + 1 >= CHECKOUT_ASKS) return void (stopped.value = true)
    timer = setTimeout(() => void ask(tries + 1), wait)
  }
  /** From the start: the person asked for it, or the page opened. */
  function check() {
    state.value = id.value ? 'checking' : null
    slow.value = stopped.value = false
    payment.value = null
    void ask()
  }
  onMounted(() => { watch([id, () => session.workspaceId], check, { immediate: true }) })
  // the gateway's answer came in: ask at once instead of at the next turn
  useLive('billing', () => (state.value === 'checking' ? ask() : undefined), { poll: 0 })
  onScopeDispose(() => { turn++; clearTimeout(timer) })
  return { state, slow, stopped, payment, check }
}
