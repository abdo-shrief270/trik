import type { components } from '~/types/api'
import type { ContactProfile } from '../../contacts/utils/customers'
import { cleanReason, openOrders } from '../utils/customerSafety'

type Order = components['schemas']['Order']

/**
 * Block, unblock, flag and unflag a customer from a dialog (W62; #72, #79). Unlike `useContactActions` (the old
 * page), a failure stays in the dialog: `error` is the message to show above the buttons, and the reason typed is
 * kept. Each answers the new profile, or null when it failed or one is already running.
 */
export function useCustomerSafety(id: () => string | null | undefined) {
  const { t } = useI18n()
  const busy = ref(false)
  const error = ref('')

  async function run(request: (contact: string) => Promise<{ data: ContactProfile }>): Promise<ContactProfile | null> {
    const contact = id()
    if (!contact || busy.value) return null
    busy.value = true
    error.value = ''
    try {
      return (await request(contact)).data
    } catch (e) {
      error.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
      return null
    } finally {
      busy.value = false
    }
  }
  const path = (contact: string) => ({ ...inWorkspace(), path: { contact } })
  return {
    busy: readonly(busy),
    error,
    block: (reason: string) => run((c) => call(useApi().PUT('/contacts/{contact}/block', { params: path(c), body: { reason: cleanReason(reason) || null } }))),
    unblock: () => run((c) => call(useApi().DELETE('/contacts/{contact}/block', { params: path(c) }))),
    flag: (reason: string) => run((c) => call(useApi().PUT('/contacts/{contact}/flag', { params: path(c), body: { reason: cleanReason(reason) } }))),
    unflag: () => run((c) => call(useApi().DELETE('/contacts/{contact}/flag', { params: path(c) }))),
  }
}

/**
 * The customer's open orders, for the block dialog's "this order stays open" note. Read only while the dialog is
 * open and only by someone who may see orders; a failure shows nothing (the note is a courtesy, not the action).
 */
export function useOpenOrders(id: () => string | null | undefined, active: () => boolean) {
  const { can } = usePermissions()
  const orders = ref<Order[]>([])
  watch([id, active], async ([contact, on]) => {
    orders.value = []
    if (!contact || !on || !can('orders.orders.view')) return
    try {
      const res = await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { contact_id: contact, per_page: 20 } } }))
      if (id() === contact && active()) orders.value = openOrders(res.data ?? [])
    } catch {
      // nothing to say: the dialog works without the note
    }
  }, { immediate: true })
  return orders
}
