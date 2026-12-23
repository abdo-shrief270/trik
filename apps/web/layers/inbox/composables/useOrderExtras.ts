import type { components } from '~/types/api'

export type OrderRisk = components['schemas']['OrderRisk']
export type OrderProfit = components['schemas']['OrderProfit']
export type CourierSuggestion = components['schemas']['CourierSuggestion']
export type DeliveryRescue = components['schemas']['DeliveryRescue']

type Part = 'risk' | 'profit' | 'courier' | 'rescues'

/**
 * What the end panel shows about the open order beyond the order itself: why it is risky, its profit, the courier
 * that does best in its area, and its delivery rescues. Each needs its own feature and permission; each is asked for
 * on its own and simply stays out when it is off, refused or not there yet (a 404 is an answer, not an error).
 */
export function useOrderExtras(order: () => { id: string; status: string; delivery?: { status?: string | null } | null } | null | undefined) {
  const { can } = usePermissions()
  const { optIn } = useFeatures()
  const risk = ref<OrderRisk | null>(null)
  const profit = ref<OrderProfit | null>(null)
  const courier = ref<CourierSuggestion | null>(null)
  const rescues = ref<DeliveryRescue[]>([])

  const wanted = computed<Part[]>(() => {
    const o = order()
    if (!o || !can('orders.orders.view')) return []
    const open = ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship'].includes(o.status)
    return [
      ...(optIn('risk') ? ['risk' as const] : []),
      ...(optIn('profit') && can('profit.finance.read') ? ['profit' as const] : []),
      ...(optIn('couriers') && open ? ['courier' as const] : []),
      ...(optIn('couriers') && o.delivery?.status === 'failed_attempt' ? ['rescues' as const] : []),
    ]
  })
  const key = computed(() => `${useSessionStore().workspaceId}|${order()?.id ?? ''}|${order()?.status ?? ''}|${order()?.delivery?.status ?? ''}|${wanted.value.join()}`)

  watch(key, async (now, before) => {
    const id = order()?.id
    if (before?.split('|')[1] !== now.split('|')[1]) {
      risk.value = null
      profit.value = null
      courier.value = null
      rescues.value = []
    }
    if (!id) return
    const params = { ...inWorkspace(), path: { order: id } }
    const quiet = async <T>(part: Part, ask: () => Promise<T>, set: (v: T | null) => void) => {
      if (!wanted.value.includes(part)) return set(null)
      const kept = { ...lastProblem }
      const value = await ask().catch(() => {
        // "not scored yet" or "not on here" must not travel with the next support request
        Object.assign(lastProblem, kept)
        return null
      })
      if (key.value === now) set(value)
    }
    await Promise.all([
      quiet('risk', async () => (await call(useApi().GET('/orders/{order}/risk', { params }))).data ?? null, (v) => (risk.value = v)),
      quiet('profit', async () => (await call(useApi().GET('/profit/orders/{order}', { params }))).data ?? null, (v) => (profit.value = v)),
      quiet('courier', async () => (await call(useApi().GET('/orders/{order}/courier-suggestion', { params }))).data ?? null, (v) => (courier.value = v)),
      quiet('rescues', async () => (await call(useApi().GET('/orders/{order}/shipment', { params }))).data?.rescues ?? [], (v) => (rescues.value = v ?? [])),
    ])
  }, { immediate: true })
  return { risk, profit, courier, rescues }
}
