import { countAlerts, type Collection, type StockAlert } from '../utils/products'

/** The words for a failed product, collection or alert call. */
export function useProductError() {
  const { t, te } = useI18n()
  return (e: unknown): string => {
    if (!(e instanceof ApiError)) return t('errors.generic')
    const key = `products.errors.${e.code}`
    if (te(key)) return t(key)
    if (e.status === 422) return t(e.field('sku') || Object.keys(e.problem.errors ?? {}).some((k) => k.endsWith('sku')) ? 'products.errors.sku-taken' : e.field('name') ? 'products.errors.name-taken' : 'products.errors.invalid')
    return t(problemMessageKey(e.problem))
  }
}

/** The collections, by name: up to 200, read a hundred at a time. */
export function useCollections(allowed: () => boolean) {
  const session = useSessionStore()
  const { data, refresh } = useAsyncData(() => `products:collections:${session.workspaceId}`, async (): Promise<Collection[]> => {
    if (!allowed()) return []
    const out: Collection[] = []
    let cursor: string | undefined
    try {
      for (let page = 0; page < 2; page++) {
        const res = await call(useApi().GET('/catalog/collections', { params: { ...inWorkspace(), query: { per_page: 100, ...(cursor ? { cursor } : {}) } } }))
        out.push(...(res.data ?? []))
        cursor = res.meta?.next_cursor ?? undefined
        if (!cursor) break
      }
    } catch {
      // the products show without them
    }
    return out
  }, { watch: [() => session.workspaceId, allowed], default: () => [], dedupe: 'defer' })
  return { collections: data, reload: () => refresh({ dedupe: 'cancel' }) }
}

/**
 * How many customers wait, per product: from the first hundred waiting alerts. `whole` is false when there are more,
 * and then no number is shown (a partial count would be a wrong one).
 */
export function useWaiting(allowed: () => boolean) {
  const session = useSessionStore()
  const alerts = shallowRef<StockAlert[]>([])
  const whole = ref(false)
  let run = 0
  async function reload(quiet = false) {
    const mine = ++run
    if (!quiet) whole.value = false
    if (!quiet) alerts.value = []
    if (!allowed()) return
    try {
      const res = await call(useApi().GET('/selling/stock-alerts', { params: { ...inWorkspace(), query: { status: 'waiting', per_page: 100 } } }))
      if (mine !== run) return
      alerts.value = res.data ?? []
      whole.value = !res.meta?.next_cursor
    } catch {
      // no counts
    }
  }
  watch([allowed, () => session.workspaceId], () => reload(), { immediate: true })
  useLive('stock_alerts', () => reload(true), { when: () => allowed() })
  return { total: computed(() => (whole.value ? alerts.value.length : null)), counts: computed(() => (whole.value ? countAlerts(alerts.value) : null)), reload: () => reload() }
}
