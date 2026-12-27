import type { components } from '~/types/api'
import type { ContactProfile } from '../utils/customers'

type Order = components['schemas']['Order']

/** One customer's profile, for the end panel of the list and for their page. `null` while it loads or when it failed. */
export function useCustomerProfile(id: () => string | null | undefined, allowed: () => boolean) {
  const session = useSessionStore()
  const profile = ref<ContactProfile | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  let run = 0
  async function load(quiet = false) {
    const contact = id()
    const mine = ++run // the last question asked is the one answered: the customer or the workspace may have changed
    if (!quiet) profile.value = null
    if (!quiet) error.value = null
    if (!contact || !allowed()) return void (loading.value = false)
    if (!quiet) loading.value = true
    try {
      const data = (await call(useApi().GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact } } }))).data
      if (mine === run) profile.value = data
    } catch (e) {
      if (mine === run && !quiet) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (mine === run) loading.value = false
    }
  }
  watch([id, () => session.workspaceId, allowed], () => load(), { immediate: true })
  useLive('contacts', () => load(!loading.value), { gap: 3_000, when: () => !!id() && allowed() })
  return { profile, loading, error, load: () => load() }
}

/** A customer's latest orders (their own filter of the orders list), for someone who may see orders. */
export function useCustomerOrders(id: () => string | null | undefined, count: number) {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const allowed = computed(() => can('orders.orders.view') && enabled('orders'))
  const orders = ref<Order[] | null>(null)
  const failed = ref(false)
  let run = 0
  async function load(quiet = false) {
    const contact = id()
    const mine = ++run
    if (!quiet) orders.value = null
    failed.value = false
    if (!allowed.value || !contact) return
    try {
      const res = await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { contact_id: contact, per_page: count } } }))
      if (mine === run) orders.value = (res.data ?? []).slice(0, count)
    } catch {
      if (mine === run) failed.value = orders.value === null
    }
  }
  watch([id, allowed, () => session.workspaceId], () => load(), { immediate: true })
  useLive('orders', () => load(true), { gap: 3_000, when: () => !!id() && allowed.value })
  return { orders, failed, load: () => load(), allowed }
}

/**
 * The customer's conversation: its tags and who holds it. Tags live on the conversation, so a customer who never
 * wrote has none and cannot get one.
 */
export function useCustomerConversation(id: () => string | null | undefined) {
  const { t } = useI18n()
  const toast = useToast()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const session = useSessionStore()
  const conversation = ref<components['schemas']['Conversation'] | null>(null)
  const saving = ref(false)
  const mayTag = computed(() => can('inbox.conversations.reply') && !!conversation.value && !session.suspended)
  async function load(quiet = false) {
    const c = id()
    if (!quiet) conversation.value = null
    if (!c || !can('inbox.conversations.view') || !enabled('inbox')) return
    try {
      const data = (await call(useApi().GET('/inbox/conversations/{conversation}', { params: { ...inWorkspace(), path: { conversation: c } } }))).data
      if (id() === c) conversation.value = data
    } catch {
      // the page works without it: no tags, no assignee
    }
  }
  watch([id, () => can('inbox.conversations.view'), () => enabled('inbox')], () => load(), { immediate: true })
  const soon = settle(() => load(true))
  onRealtime((e) => !saving.value && ((e.type === 'conversation.updated' && e.id === id()) || e.type === 'resync') && soon())
  async function setTags(tag_ids: string[]): Promise<boolean> {
    const c = conversation.value?.id
    if (!c || saving.value) return false
    saving.value = true
    try {
      const data = (await call(useApi().PATCH('/inbox/conversations/{conversation}', { params: { ...inWorkspace(), path: { conversation: c } }, body: { tag_ids } }))).data
      if (conversation.value?.id === c) conversation.value = data
      return true
    } catch (e) {
      toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
      return false
    } finally {
      saving.value = false
    }
  }
  return { conversation, mayTag, saving, setTags, load }
}
