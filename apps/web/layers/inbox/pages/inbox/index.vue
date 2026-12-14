<script setup lang="ts">
import type { Message, Order } from '../../composables/useInbox'
import { useConversation, useConversationList } from '../../composables/useInbox'
import { isInboxFilter, leaveByGoingBack, matchesConversation, type InboxFilter } from '../../utils/inbox'
import type { TemplatePayload } from '../../utils/templates'
import { resendConfirmation, useOpsError } from '../../../orders/composables/useOrderOps'

// The shared inbox: filters · conversations · chat · customer and orders. State lives in the URL (?f=, ?c=).
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const toast = useToast()
const { can, loaded: permsLoaded } = usePermissions()
useHead({ title: () => `${t('nav.inbox')} · ${t('brand.name')}` })

const filter = computed<InboxFilter>({
  get: () => (isInboxFilter(route.query.f) ? route.query.f : 'open'),
  set: (f) => router.replace({ query: { ...route.query, f, c: undefined, p: undefined } }),
})
const unreadOnly = ref(false)
const selected = computed(() => (typeof route.query.c === 'string' ? route.query.c : null))

const list = useConversationList(filter, unreadOnly)
// Find in the list: narrows the conversations already loaded (the API has no search yet), by name, phone or last message.
const search = ref('')
const shown = computed(() => list.items.value.filter((c) => matchesConversation(c, search.value)))
watch(filter, () => (search.value = ''))
const chat = useConversation(selected)

// Team names for assignment and "sent by" (needs workspace.members.view; agents fall back to "teammate").
const { data: members } = useAsyncData(
  () => `members:${session.workspaceId}`,
  async () => {
    try {
      return (await call(useApi().GET('/workspace/members', { params: inWorkspace() }))).data ?? []
    } catch {
      return []
    }
  },
  { watch: [() => session.workspaceId], default: () => [] },
)
const nameOf = (id?: string | null) => (id ? (id === session.user?.id ? t('inbox.youName') : members.value.find((m) => m.user_id === id)?.name ?? null) : null)

const groups = computed(() => [{
  id: 'queue',
  label: t('inbox.queue'),
  items: [
    { id: 'open', label: t('inbox.filters.open') },
    { id: 'mine', label: t('inbox.filters.mine'), count: session.workspace?.badges?.assigned_to_me ?? 0 },
    { id: 'unassigned', label: t('inbox.filters.unassigned') },
    { id: 'closed', label: t('inbox.filters.closed') },
  ],
}])

// Keep the open conversation's row up to date (read, assignment, status).
watch(() => chat.conversation.value, (c) => c && list.patchLocal(c))

function explain(e: unknown) {
  if (!(e instanceof ApiError)) return t('errors.generic')
  const specific = `inbox.errors.${e.code}`
  return t(specific) !== specific ? t(specific) : t(problemMessageKey(e.problem))
}

// The window closed while the page was open (our clock hadn't caught up): show the templates instead.
const justClosed = ref<string | null>(null)
watch(selected, () => (justClosed.value = null))

async function send(text: string, key: string = crypto.randomUUID()) {
  try {
    await chat.send(text, key)
    void list.refresh()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'window-closed') {
      // the text can't go out any more: drop it and offer a template
      chat.discard(`local-${key}`)
      justClosed.value = selected.value
      chat.markWindowClosed()
      return
    }
    toast.error(explain(e))
  }
}

async function sendTemplate(template: TemplatePayload, key: string) {
  await chat.sendTemplate(template, key)
  justClosed.value = null
  void list.refresh()
}
function retry(m: Message) {
  if (m.local) void send(m.local.text, m.local.key)
}

async function assign(userId: string | null) {
  try {
    await chat.update({ assignee_id: userId })
    toast.success(userId ? t('inbox.assignedTo', { name: nameOf(userId) ?? t('inbox.teammate') }) : t('inbox.unassignedDone'))
    void session.load()
  } catch (e) {
    toast.error(explain(e))
  }
}

async function setStatus(status: 'open' | 'closed') {
  try {
    await chat.update({ status })
    toast.success(status === 'closed' ? t('inbox.closedDone') : t('inbox.reopenedDone'))
    void list.refresh()
  } catch (e) {
    toast.error(explain(e))
  }
}

// Orders: confirm at once, cancel after a question.
const busyOrder = ref<{ id: string; action: 'confirm' | 'cancel' | 'resend' } | null>(null)
const explainOps = useOpsError()
const cancelling = ref<Order | null>(null)
const cancelOpen = computed({ get: () => !!cancelling.value, set: (v) => { if (!v) cancelling.value = null } })

async function orderAction(order: Order, action: 'confirm' | 'cancel' | 'resend') {
  if (busyOrder.value) return
  if (action === 'cancel' && cancelling.value?.id !== order.id) {
    cancelling.value = order
    return
  }
  cancelling.value = null
  busyOrder.value = { id: order.id, action }
  try {
    if (action === 'resend') {
      // The confirmation message again, now (#105): the key is per click, the API sends at most one.
      const result = await resendConfirmation(order.id)
      if (result === 'sent') toast.success(t('ops.next.resent', { n: orderNo(order.number) }))
      else if (result === 'skipped') toast.info(t('ops.next.resendSkipped'))
      else toast.error(explainOps(new ApiError({ status: 409, code: result.code })))
      chat.reloadOrders()
      return
    }
    await chat.orderAction(order, action)
    toast.success(t(action === 'confirm' ? 'order.confirmedDone' : 'order.cancelledDone', { n: orderNo(order.number) }))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busyOrder.value = null
  }
}

// "Create order" for this customer (#112): the sheet, from the chat header, the customer panel or N.
const creating = ref(false)
const canCreateOrder = computed(() => can('orders.orders.create') && !chat.ordersHidden.value && !!chat.conversation.value)
function openCreate() {
  if (!canCreateOrder.value) return false
  creating.value = true
}

// Leaving a view that was opened from the one before it (list → chat → customer) steps back in history, so the
// browser's Back button is not left with a second copy of the same view; a view opened from a link is replaced.
function leave(query: Record<string, string | undefined>) {
  const to = { query: { ...route.query, ...query } }
  if (leaveByGoingBack(window.history.state?.back, router.resolve(to).fullPath)) router.back()
  else void router.replace(to)
}
// Keyboard: Esc closes the chat on narrow screens (the list comes back).
function close() {
  leave({ c: undefined, p: undefined })
}

// Narrow screens show one thing at a time: the list, then the chat (?c=), then the customer and their orders
// (?p=customer). From `md` the list stays beside the chat; from `2xl` the customer panel does too (below that it
// takes the chat's place, so the chat is never squeezed between two columns).
const md = useBreakpoint('md')
const view = computed<'list' | 'chat' | 'customer'>(() => (!selected.value ? 'list' : route.query.p === 'customer' ? 'customer' : 'chat'))
function openCustomer() {
  router.push({ query: { ...route.query, p: 'customer' } })
}
function closeCustomer() {
  leave({ p: undefined })
}
watch(view, (v, was) => v === 'chat' && was === 'customer' && nextTick(() => chatView.value?.toBottom()))

// Where one view replaces another (phones; the customer panel below `2xl`), the keyboard and screen readers follow:
// focus goes to the new view's back button, or back in the list to the conversation that was open.
const root = ref<HTMLElement | null>(null)
const xxl = useBreakpoint('2xl')
const lastOpen = ref<string | null>(null)
watch(selected, (_, was) => (lastOpen.value = was ?? lastOpen.value))
function focusView(v: 'list' | 'chat' | 'customer') {
  const el = v === 'list'
    ? (lastOpen.value && root.value?.querySelector<HTMLElement>(`[data-conversation="${CSS.escape(lastOpen.value)}"]`)) || root.value?.querySelector<HTMLElement>('[data-view-focus="list"]')
    : root.value?.querySelector<HTMLElement>(`[data-view-focus="${v}"]`)
  el?.focus()
}
const replaces = (v: string, was: string) => (!md.value && v !== was) || (!xxl.value && (v === 'customer' || was === 'customer'))
watch(view, (v, was) => replaces(v, was) && nextTick(() => focusView(v)))
// The chat arrives after its outline: the outline's back button had focus and is gone.
watch(() => chat.conversation.value?.id, (id) => id && !md.value && nextTick(() => (document.activeElement === document.body || !document.activeElement) && focusView(view.value)))

// Keyboard: J / K move through the conversations (Enter opens the focused one), R goes to the reply box, / to the
// search box. Listed in the shortcuts sheet (`?`).
const chatView = ref<{ toBottom: () => void; focusComposer: () => void } | null>(null)
function moveConversation(delta: 1 | -1) {
  const links = [...(root.value?.querySelectorAll<HTMLElement>('[data-conversation]') ?? [])]
  const active = document.activeElement as HTMLElement | null
  let at = links.findIndex((l) => l === active)
  if (at === -1) at = links.findIndex((l) => l.dataset.conversation === selected.value)
  const to = links[moveIndex(at, links.length, delta)]
  if (!to) return false
  to.focus()
  to.scrollIntoView({ block: 'nearest' })
}
useShortcuts({
  j: () => moveConversation(1),
  k: () => moveConversation(-1),
  r: () => (chatView.value && view.value !== 'customer' ? chatView.value.focusComposer() : false),
  n: () => openCreate(),
  '/': () => {
    const box = root.value?.querySelector<HTMLElement>('[data-inbox-search] input')
    if (!box || !box.offsetParent) return false
    box.focus()
  },
})

// One h1 per view: the list's title, or on a phone whatever fills the screen.
const listTag = computed(() => (md.value || view.value === 'list' ? 'h1' : 'h2'))
const filterChip = chipModel(filter)
const unreadChip = computed({ get: () => (unreadOnly.value ? ['unread'] : []), set: (v: string | string[] | undefined) => (unreadOnly.value = Array.isArray(v) && v.includes('unread')) })
</script>

<template>
  <div ref="root" class="flex min-h-0 flex-1">
    <!-- Conversations -->
    <section
      class="flex w-full shrink-0 flex-col border-e border-line bg-surface md:w-[340px]"
      :class="selected ? 'max-md:hidden' : ''"
      :aria-label="t('inbox.conversations')"
    >
      <header class="border-b border-line px-4 py-3">
        <div class="flex min-h-10 items-center justify-between gap-2">
          <component :is="listTag" tabindex="-1" data-view-focus="list" class="font-display text-h2 font-bold tracking-[-0.02em] outline-none">{{ t('nav.inbox') }}</component>
          <UiFilterChips v-model="unreadChip" multiple :label="t('inbox.unreadOnlyLong')" :chips="[{ id: 'unread', label: t('inbox.unreadOnly') }]" />
        </div>
        <!-- From `md` the list is a 340 px column: the queues wrap so "Closed" is never scrolled out of sight -->
        <UiFilterChips v-model="filterChip" class="mt-2" :wrap="md" :label="t('inbox.queue')" :chips="groups[0]!.items" />
        <UiSearchField v-if="list.items.value.length > 5 || search" v-model="search" data-inbox-search class="mt-3" :label="t('inbox.search.label')" :placeholder="t('inbox.search.placeholder')" />
      </header>

      <div class="flex-1 overflow-y-auto">
        <div v-if="list.loading.value && !list.items.value.length" aria-busy="true">
          <div v-for="i in 7" :key="i" class="flex gap-3 border-b border-line px-4 py-3.5">
            <UiSkeleton class="size-10 shrink-0 !rounded-chip" />
            <div class="flex-1 space-y-2 pt-0.5"><div class="flex justify-between gap-6"><UiSkeleton class="h-4 w-1/2" /><UiSkeleton class="h-3 w-10" /></div><UiSkeleton class="h-3 w-3/4" /></div>
          </div>
        </div>
        <UiErrorState v-else-if="list.error.value" compact :message="explain(list.error.value)" :request-id="list.error.value.problem.requestId" :retrying="list.loading.value" @retry="list.reload()" />
        <template v-else-if="!list.items.value.length">
          <UiEmptyState v-if="unreadOnly" variant="filtered" :title="t('inbox.emptyUnread.title')" :body="t('inbox.emptyUnread.body')">
            <UiButton variant="secondary" size="sm" @click="unreadOnly = false">{{ t('inbox.emptyUnread.showAll') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState
            v-else-if="filter === 'open'"
            variant="first-run"
            icon="inbox"
            :title="t('inbox.empty.open.title')"
            :body="t('inbox.empty.open.body')"
            :steps="[t('inbox.empty.open.step1'), t('inbox.empty.open.step2')]"
            :learn-more-href="helpUrl('inbox', locale)"
            :learn-more-label="t('inbox.empty.open.guide')"
          >
            <SetupHint :needs="['whatsapp']" />
          </UiEmptyState>
          <UiEmptyState v-else :variant="filter === 'closed' ? 'default' : 'done'" :title="t(`inbox.empty.${filter}.title`)" :body="t(`inbox.empty.${filter}.body`)" />
        </template>
        <UiEmptyState v-else-if="!shown.length" compact variant="filtered" :title="t('inbox.search.none')" :body="t(list.hasMore.value ? 'inbox.search.noneMore' : 'inbox.search.noneAll')">
          <UiButton variant="secondary" size="sm" @click="search = ''">{{ t('inbox.search.clear') }}</UiButton>
        </UiEmptyState>
        <ul v-else>
          <li v-for="c in shown" :key="c.id">
            <ConversationItem :conversation="c" :active="c.id === selected" :assignee-name="nameOf(c.assignee_id)" />
          </li>
        </ul>
        <div v-if="list.items.value.length" class="px-4 py-3">
          <UiPagination :loaded="list.items.value.length" :has-more="list.hasMore.value" :loading="list.loading.value" @load-more="list.loadMore()" />
        </div>
      </div>
    </section>

    <!-- Chat -->
    <template v-if="selected">
      <!-- Loading: a chat's outline (header, a few bubbles, the reply box) -->
      <div v-if="chat.loading.value && !chat.conversation.value" class="flex min-w-0 flex-1 flex-col" aria-busy="true">
        <div class="flex items-center gap-3 border-b border-line bg-surface px-3 py-3 md:px-5">
          <UiButton class="md:hidden" data-view-focus="chat" icon="arrowStart" :label="t('inbox.backToList')" variant="ghost" size="sm" @click="close" />
          <component :is="md ? 'h2' : 'h1'" class="sr-only">{{ t('inbox.loadingChat') }}</component>
          <UiSkeleton class="size-10 !rounded-chip" /><div class="space-y-2"><UiSkeleton class="h-4 w-32" /><UiSkeleton class="h-3 w-24" /></div>
        </div>
        <div class="flex-1 space-y-3 px-3 py-4 md:px-5">
          <UiSkeleton class="h-12 w-3/5 !rounded-card" /><UiSkeleton class="ms-auto h-10 w-2/5 !rounded-card" /><UiSkeleton class="h-16 w-1/2 !rounded-card" /><UiSkeleton class="ms-auto h-10 w-1/3 !rounded-card" />
        </div>
        <div class="border-t border-line bg-surface px-3 py-3 md:px-5"><UiSkeleton class="h-20 w-full !rounded-card" /></div>
      </div>
      <div v-else-if="chat.error.value" class="flex min-w-0 flex-1 items-center justify-center">
        <UiErrorState :message="explain(chat.error.value)" :request-id="chat.error.value.problem.requestId" no-retry>
          <UiButton variant="secondary" @click="close"><UiIcon name="arrowStart" :size="16" />{{ t('inbox.backToList') }}</UiButton>
        </UiErrorState>
      </div>
      <template v-else-if="chat.conversation.value && permsLoaded">
        <ChatView
          ref="chatView"
          :class="view === 'customer' ? 'max-2xl:hidden' : ''"
          :heading-tag="!md && view === 'chat' ? 'h1' : 'h2'"
          :conversation="chat.conversation.value"
          :messages="chat.messages.value"
          :has-older="chat.hasOlder.value"
          :loading-older="chat.loadingOlder.value"
          :orders="chat.orders.value"
          :members="members"
          :can="can"
          :busy-order="busyOrder"
          :can-create-order="canCreateOrder"
          :just-closed="justClosed === selected"
          :send-template="sendTemplate"
          @keydown.esc="close"
          @back="close"
          @customer="openCustomer"
          @send="send"
          @retry="retry"
          @discard="chat.discard($event.id!)"
          @older="chat.loadOlder()"
          @assign="assign"
          @status="setStatus"
          @order-action="orderAction"
          @create-order="openCreate"
        />
        <CustomerPanel
          :class="view === 'customer' ? 'max-2xl:min-w-0 max-2xl:flex-1' : 'max-2xl:hidden'"
          :heading-tag="!md && view === 'customer' ? 'h1' : 'h2'"
          :conversation="chat.conversation.value"
          :orders="chat.orders.value"
          :orders-hidden="chat.ordersHidden.value"
          :can-confirm="can('orders.orders.confirm')"
          :can-update="can('orders.orders.update')"
          :can-create-order="canCreateOrder"
          :busy-order="busyOrder"
          @back="closeCustomer"
          @order-action="orderAction"
          @create-order="openCreate"
        />
        <ChatOrderSheet v-model="creating" :conversation="chat.conversation.value" @created="chat.addOrder($event)" />
      </template>
    </template>
    <section v-else class="flex-1 items-center justify-center max-md:hidden md:flex">
      <UiEmptyState icon="inbox" :title="t('inbox.pick.title')" :body="t('inbox.pick.body')" />
    </section>

    <UiModal v-model="cancelOpen" :title="t('order.cancelTitle', { n: orderNo(cancelling?.number) })" size="sm">
      <p class="text-body leading-relaxed text-muted">{{ t('order.cancelBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="cancelling = null">{{ t('order.keep') }}</UiButton>
        <UiButton variant="danger" @click="cancelling && orderAction(cancelling, 'cancel')">{{ t('order.cancelYes') }}</UiButton>
      </template>
    </UiModal>
  </div>
</template>
