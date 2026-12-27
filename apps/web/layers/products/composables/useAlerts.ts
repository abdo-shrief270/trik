import type { components } from '~/types/api'
import type { Product, StockAlert } from '../utils/products'

/**
 * Back-in-stock alerts (#199), of one product or all, with the customers' names (and the products', in the list of
 * all): the alert carries only their ids, so a page is short and each name is read once.
 */
export function useAlerts(query: () => { status?: StockAlert['status']; product_id?: string } | null, per: number, known: () => readonly Product[]) {
  const { t } = useI18n()
  const toast = useToast()
  const confirm = useConfirm()
  const { can } = usePermissions()
  const session = useSessionStore()
  const explain = useProductError()
  const allowed = computed(() => can('selling.carts.manage'))
  const list = useCursorPages<StockAlert>(async (cursor) => {
    const res = await call(useApi().GET('/selling/stock-alerts', { params: { ...inWorkspace(), query: { ...query(), per_page: per, ...(cursor ? { cursor } : {}) } } }))
    return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
  }, () => JSON.stringify([query(), session.workspaceId, allowed.value]), () => allowed.value && query() !== null, ['stock_alerts'])
  const people = useNamed<components['schemas']['ContactProfile']>(async (contact) => (await call(useApi().GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact } } }))).data)
  const products = useNamed<Product>(async (product) => (await call(useApi().GET('/catalog/products/{product}', { params: { ...inWorkspace(), path: { product } } }))).data)
  watch([list.rows, () => can('contacts.contacts.view')], () => {
    if (can('contacts.contacts.view')) void people.ask(list.rows.value.map((a) => a.contact_id))
    void products.ask(list.rows.value.map((a) => a.product_id).filter((id) => !known().some((p) => p.id === id)))
  }, { immediate: true })
  const productOf = (a: StockAlert) => known().find((p) => p.id === a.product_id) ?? products.found.get(a.product_id) ?? null

  const busy = ref<string | null>(null)
  async function cancel(a: StockAlert): Promise<boolean> {
    if (busy.value || !(await confirm({ title: t('products.alerts.cancelTitle'), body: t('products.alerts.cancelBody'), confirmLabel: t('products.alerts.cancel'), tone: 'danger' }))) return false
    busy.value = a.id
    try {
      const data = (await call(useApi().POST('/selling/stock-alerts/{alert}/cancel', { params: { ...inWorkspace(), path: { alert: a.id } } }))).data
      if (query()?.status && data.status !== query()?.status) list.remove(a.id)
      else list.replace(data)
      toast.success(t(data.status === 'cancelled' ? 'products.alerts.cancelled' : 'products.alerts.tooLate'))
      return true
    } catch (e) {
      toast.error(explain(e))
      return false
    } finally {
      busy.value = null
    }
  }
  return { ...list, allowed, personOf: (a: StockAlert) => people.found.get(a.contact_id), productOf, busy, cancel }
}
