import type { components } from '~/types/api'
import { attemptKeys, keyedAttempts, opsErrorKeys, type approveBody } from '../utils/ops'

export type ChangeRequest = components['schemas']['ChangeRequest']
export type OrderShipment = components['schemas']['OrderShipment']
export type CouriersSettings = components['schemas']['CouriersSettings']

/** The message for a failed order-ops call, in the user's language (never the server's English text or a raw code). */
export function useOpsError() {
  const { t, te } = useI18n()
  return (e: unknown): string => {
    if (!(e instanceof ApiError)) return t('errors.generic')
    return t(opsErrorKeys(e.problem).find((k) => te(k)) ?? problemMessageKey(e.problem))
  }
}

/**
 * Runs a write that needs an Idempotency-Key, once at a time: a second call while one is running is ignored (no
 * double submit), a retry of the same payload after a network or gateway failure reuses the key, and a changed
 * payload or a definite answer starts a new attempt.
 *
 *   const book = useAttempt((key, provider: string) => call(api.POST(…, { params: { header: { 'Idempotency-Key': key } } })))
 *   await book.run(provider)   // undefined when one is already running
 */
export function useAttempt<A extends unknown[], R>(send: (key: string, ...args: A) => Promise<R>) {
  const keys = attemptKeys()
  const busy = ref(false)
  async function run(...args: A): Promise<R | undefined> {
    if (busy.value) return undefined
    busy.value = true
    try {
      const res = await send(keys.keyFor(args), ...args)
      keys.done()
      return res
    } catch (e) {
      keys.failed(e instanceof ApiError ? e.problem : null)
      throw e
    } finally {
      busy.value = false
    }
  }
  return { run, busy: readonly(busy) }
}

/** An order's change requests (#111), newest first; refetched when one changes (`change_request.updated`). */
export function useChangeRequests(orderId: Ref<string | null | undefined>) {
  const list = ref<ChangeRequest[]>([])
  const loading = ref(false)
  const failed = ref(false)
  const path = (id: string) => ({ ...inWorkspace(), path: { order: id } })

  async function load() {
    const id = orderId.value
    if (!id) return
    loading.value = true
    try {
      const res = await call(useApi().GET('/orders/{order}/change-requests', { params: path(id) }))
      if (orderId.value === id) {
        list.value = res.data ?? []
        failed.value = false
      }
    } catch {
      if (orderId.value === id) failed.value = true
    } finally {
      loading.value = false
    }
  }

  const approve = useAttempt(async (key: string, requestId: string, body: ReturnType<typeof approveBody>) => {
    const id = orderId.value!
    const res = await call(useApi().POST('/orders/{order}/change-requests/{changeRequest}/approve', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { order: id, changeRequest: requestId } },
      body,
    }))
    return res.data
  })
  const reject = useAttempt(async (key: string, requestId: string, reason: string) => {
    const id = orderId.value!
    const res = await call(useApi().POST('/orders/{order}/change-requests/{changeRequest}/reject', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { order: id, changeRequest: requestId } },
      body: reason.trim() ? { reason: reason.trim() } : {},
    }))
    return res.data
  })

  watch(orderId, () => {
    list.value = []
    void load()
  }, { immediate: true })
  const soon = settle(load)
  onRealtime((e) => ((e.type === 'change_request.updated' && e.order_id === orderId.value) || e.type === 'resync') && soon())

  return { list, loading, failed, load, approve, reject }
}

/** An order's shipment, tracking history and delivery messages (#113, #114); refetched when the order moves. */
export function useShipment(orderId: Ref<string | null | undefined>) {
  const data = ref<OrderShipment | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)

  async function load() {
    const id = orderId.value
    if (!id) return
    loading.value = true
    try {
      const res = await call(useApi().GET('/orders/{order}/shipment', { params: { ...inWorkspace(), path: { order: id } } }))
      if (orderId.value === id) {
        data.value = res.data ?? null
        error.value = null
      }
    } catch (e) {
      if (orderId.value === id) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      loading.value = false
    }
  }

  const book = useAttempt(async (key: string, provider: string) => {
    const id = orderId.value!
    const res = await call(useApi().POST('/orders/{order}/shipment', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { order: id } },
      body: { provider },
    }))
    return res.data
  })

  watch(orderId, () => {
    data.value = null
    void load()
  }, { immediate: true })
  const soon = settle(load)
  onRealtime((e) => ((e.type === 'order.updated' && e.id === orderId.value) || e.type === 'resync') && soon())

  return { data, loading, error, load, book }
}

/** The couriers the workspace can book with (the settings' read-only `providers`); empty when it may not see them. */
export function useCourierProviders() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { data } = useAsyncData(
    () => `courier-providers:${session.workspaceId}`,
    async () => {
      if (!can('couriers.settings.view')) return []
      try {
        return [...((await call(useApi().GET('/couriers/settings', { params: inWorkspace() }))).data?.providers ?? [])]
      } catch {
        return []
      }
    },
    { watch: [() => session.workspaceId, () => can('couriers.settings.view')], default: () => [] as string[] },
  )
  return data
}

/**
 * Contacts whose customer answered a review request with "bad" while this tab was open (`review.unhappy`): the
 * inbox marks their conversation. Kept for the session only: the conversation itself is already open and unread.
 */
export const useUnhappyReviews = () => useState<string[]>('unhappy-reviews', () => [])

// One attempt per order: a retry after a timeout or a gateway error reuses the Idempotency-Key, so the customer is
// not sent two reminders; a definite answer (or a success) ends the attempt and the next click is a new reminder.
const resendKeys = keyedAttempts()

/**
 * Sends an order's confirmation message again now (POST /confirmation/bulk, action `remind`, one order). Returns
 * `sent`, `skipped` (nothing to send: the order moved on) or the problem code the API gave for it.
 */
export async function resendConfirmation(orderId: string, key?: string): Promise<'sent' | 'skipped' | { code: string }> {
  const keys = resendKeys(orderId)
  let res
  try {
    res = await call(useApi().POST('/confirmation/bulk', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key ?? keys.keyFor(orderId) } },
      body: { action: 'remind', order_ids: [orderId] },
    }))
  } catch (e) {
    keys.failed(e instanceof ApiError ? e.problem : null)
    throw e
  }
  keys.done()
  const r = (res.data ?? [])[0] as { result?: string; code?: string } | undefined
  if (r?.result === 'ok' || r?.result === 'sent' || r?.result === 'started') return 'sent'
  if (r?.result === 'skipped' || r?.result === 'not_found') return 'skipped'
  return { code: r?.code ?? 'unknown' }
}
