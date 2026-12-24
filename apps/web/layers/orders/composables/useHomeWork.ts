import type { NextConversation, NextOrder, NextRescue } from '../utils/home'
import { doNext } from '../utils/home'

type Counts = Partial<Record<'new' | 'awaiting_customer' | 'needs_call' | 'confirmed' | 'cancelled', number>>

/**
 * Everything Home's "Do next" is made of (W2): the first page of each open board column (longest waiting first),
 * the delivery rescues that need a person, and the member's own unread conversations. Each part is asked for only
 * where its feature is on and the member may see it, and a part that fails leaves the others on screen; `failed`
 * is true when nothing at all could be read. Follows live updates; a teammate's change shows within seconds.
 */
export function useHomeWork() {
  const session = useSessionStore()
  const { can, loaded: permsLoaded } = usePermissions()
  const { enabled, view, pending: featuresPending } = useFeatures()
  const seesOrders = computed(() => enabled('orders') && can('orders.orders.view'))
  const seesRescues = computed(() => seesOrders.value && view('couriers') === 'on')
  const seesInbox = computed(() => enabled('inbox') && can('inbox.conversations.view'))
  const ready = computed(() => permsLoaded.value && !featuresPending.value)

  const { data, status, refresh } = useAsyncData(
    () => `home-work:${session.workspaceId}`,
    async () => {
      if (!ready.value) return null
      let asked = 0
      let failed = 0
      const last = { problem: null as ApiError | null }
      async function part<T>(on: boolean, load: () => Promise<T>): Promise<T | null> {
        if (!on) return null
        asked++
        try {
          return await load()
        } catch (e) {
          failed++
          last.problem = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
          return null
        }
      }
      const column = (stage: 'new' | 'awaiting_customer' | 'needs_call') => part(seesOrders.value, () => call(useApi().GET('/orders/board', { params: { ...inWorkspace(), query: { stage, per_page: 20 } } })))
      const [calls, fresh, awaiting, rescues, chats] = await Promise.all([
        column('needs_call'), column('new'), column('awaiting_customer'),
        part(seesRescues.value, () => call(useApi().GET('/couriers/rescues', { params: { ...inWorkspace(), query: { status: 'needs_agent', per_page: 20 } } }))),
        part(seesInbox.value, () => call(useApi().GET('/inbox/conversations', { params: { ...inWorkspace(), query: { status: 'open', assignee: 'me', unread: true, per_page: 10 } } }))),
      ])
      const counts = ((calls ?? fresh ?? awaiting)?.counts ?? null) as Counts | null
      return {
        orders: [...(calls?.data ?? []), ...(fresh?.data ?? []), ...(awaiting?.data ?? [])] as NextOrder[],
        rescues: (rescues?.data ?? []) as NextRescue[],
        /** How many rescues need a person; null when there may be more than were read. */
        rescueCount: rescues && !rescues.meta?.next_cursor ? (rescues.data ?? []).length : null,
        conversations: (chats?.data ?? []) as NextConversation[],
        counts,
        /** The longest wait in "Needs a call" (its first order), in seconds. */
        oldestCall: ((calls?.data ?? [])[0] as NextOrder | undefined)?.waiting_seconds ?? null,
        failed: asked > 0 && failed === asked ? last.problem : null,
      }
    },
    { watch: [() => session.workspaceId, ready, seesOrders, seesRescues, seesInbox] },
  )

  // A busy shop changes an order every second, and one refresh is five requests out of the member's 120 a minute: a
  // change shows within two seconds, a stream of them at most every 15, and nothing is asked while the tab is hidden.
  let last = 0
  let due: ReturnType<typeof setTimeout> | undefined
  let missed = false
  function ask() {
    due = undefined
    if (document.visibilityState !== 'visible') return void (missed = true)
    missed = false
    last = Date.now()
    void refresh()
  }
  const soon = () => { due ??= setTimeout(ask, Math.max(1500, last + 15_000 - Date.now())) }
  const seen = () => { if (missed && document.visibilityState === 'visible') soon() }
  onMounted(() => document.addEventListener('visibilitychange', seen))
  onRealtime((e) => (e.type === 'order.updated' || e.type === 'confirmation.escalated' || e.type === 'change_request.updated' || e.type === 'delivery_rescue.needs_agent' || e.type === 'resync') && soon())
  let timer: ReturnType<typeof setInterval> | undefined
  onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && !realtimeConnected.value && void refresh(), 60_000)))
  onBeforeUnmount(() => { clearInterval(timer); clearTimeout(due); document.removeEventListener('visibilitychange', seen) })

  // A rescue an agent finished here stays "needs an agent" in the API: it is done for this person
  const settled = useSettledRescues()
  const rescues = computed(() => (data.value?.rescues ?? []).filter((r) => !settled.value[r.id]))
  const rescueCount = computed(() => (data.value?.rescueCount == null ? null : rescues.value.length))
  const items = computed(() => (data.value ? doNext({ ...data.value, rescues: rescues.value }) : []))
  const loading = computed(() => !data.value && (status.value === 'pending' || status.value === 'idle' || !ready.value))
  return { data, items, rescueCount, loading, refresh, seesOrders, seesRescues, seesInbox }
}
