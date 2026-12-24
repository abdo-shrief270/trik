<script setup lang="ts">
import type { Conversation, Message, Note, Order } from '../composables/useInbox'
import type { InboxTag } from '../composables/useInboxTools'
import type { Collision } from './ChatComposer.vue'
import type { MediaFile } from '../utils/attachments'
import { isEventMark, isPaymentMark, settledPayments, withOrderActivity, type ConversationPayment, type OrderEvent } from '../utils/orders'
import { groupByDay, isOrderMark, messageView, withOrderMarks } from '../utils/inbox'
import { PRIORITIES, PRIORITY_STYLE, isNoteMark, untilLabel, withNotes, type Person, type Priority, type SnoozeChoice } from '../utils/tools'
import { canResendConfirmation, needsDecision, nextStep } from '../../orders/utils/ops'
import { customerLanguage, type TemplatePayload } from '../utils/templates'

const props = defineProps<{
  conversation: Conversation
  messages: Message[]
  /** Internal notes of the loaded pages (shown between the messages, by time). */
  notes?: Note[]
  /** What happened to the customer's orders, and what they were asked to pay, in the same pages (W1). */
  orderEvents?: OrderEvent[]
  payments?: ConversationPayment[]
  /** The workspace's tag catalogue, and whether this person may add to it. */
  tags?: InboxTag[]
  canManageTags?: boolean
  /** Teammates here right now (user ids). */
  presence?: { typing: string[]; viewing: string[] }
  collision?: Collision | null
  /** The workspace's time zone (snooze times). */
  timeZone?: string
  saveNote?: (body: string, mentions: string[]) => Promise<boolean>
  editNote?: (note: Note, body: string) => Promise<boolean>
  hasOlder: boolean
  loadingOlder: boolean
  orders: Order[] | null
  members: { user_id?: string; name?: string }[]
  can: (p: string) => boolean
  busyOrder: { id: string; action: 'confirm' | 'cancel' | 'resend' } | null
  /** May create an order for this customer (orders.orders.create, and orders are visible). */
  canCreateOrder?: boolean
  /** A text send just got 409 window-closed: the composer says so above the templates. */
  justClosed?: boolean
  sendTemplate: (template: TemplatePayload, key: string) => Promise<void>
  /** `h1` when the chat is the whole screen (a phone), else `h2`. */
  headingTag?: 'h1' | 'h2'
}>()
const emit = defineEmits<{
  send: [text: string, file: MediaFile | null]
  retry: [Message]
  discard: [Message]
  older: []
  assign: [string | null]
  status: ['open' | 'closed']
  priority: [Priority]
  tags: [string[]]
  snooze: [SnoozeChoice]
  unsnooze: []
  removeNote: [Note]
  typing: [boolean]
  sendAnyway: [text: string, file: MediaFile | null]
  review: []
  windowClosed: []
  tagsCreated: []
  orderAction: [Order, 'confirm' | 'cancel' | 'resend']
  createOrder: []
  /** Phone: back to the list. */
  back: []
  /** Below 1200 px: show the customer and their orders. */
  customer: []
}>()
const { t, locale } = useI18n()
const session = useSessionStore()

const name = computed(() => props.conversation.contact?.name || props.conversation.identity?.name || formatPhone(props.conversation.contact?.phone))
const desk = useMediaQuery(FRAME_QUERY.desk)
const md = useBreakpoint('md')
const channel = computed(() => props.conversation.channel ?? 'whatsapp')
// Under the name: the channel, then the number the chat is on when there are several, else the customer's phone.
const { byId: numberById, active: waNumbers } = useWhatsAppNumbers()
const line = computed(() => {
  const n = waNumbers.value.length > 1 ? numberById(props.conversation.number_id) : null
  return n ? n.label?.trim() || n.display_phone_number || '' : ''
})
const PRIORITY_LIST = PRIORITIES
// The confirm signature (M6) on the order bar: the chip draws itself while the request is already on its way.
const trikd = useTrikd({ stay: true })
const confirmed = ref<string | null>(null)
function confirmOrder(order: Order) {
  confirmed.value = order.id
  trikd.play()
  emit('orderAction', order, 'confirm')
}
watch(() => props.busyOrder, (now, was) => {
  // the request ended: if the order did not become confirmed, the chip goes back
  if (was && !now && confirmed.value && props.orders?.find((o) => o.id === confirmed.value)?.status !== 'confirmed') {
    trikd.fail()
    confirmed.value = null
  }
})
watch(() => props.conversation.id, () => {
  trikd.undo()
  confirmed.value = null
})
// Messages, and the orders created from this chat where they happened.
const payments = computed(() => settledPayments(props.payments ?? [], props.orderEvents ?? []))
/** The payments whose message is on screen, by that message: their card sits under it. */
const carried = computed(() => {
  const shown = new Set(props.messages.map((m) => m.id))
  return new Map(payments.value.filter((p) => p.message_id && shown.has(p.message_id)).map((p) => [p.message_id as string, p]))
})
const groups = computed(() => {
  const marks = withOrderMarks(props.messages, props.orders, props.conversation.id, props.hasOlder)
  const marked = new Set(marks.filter(isOrderMark).map((m) => m.order.id))
  return groupByDay(withNotes(withOrderActivity(marks, props.orderEvents ?? [], payments.value, { marked, carried: new Set(carried.value.keys()) }), props.notes ?? []))
})
/** The events carry amounts without a currency: the order's own when it is loaded, else the workspace's. */
const { currency } = useWorkspaceSettings()
const currencyOf = (orderId: string) => props.orders?.find((o) => o.id === orderId)?.total?.currency ?? currency.value
const asMessage = (m: unknown) => m as Message
// Only what arrives while the chat is open moves: a message of the other side, or your own as it leaves (not again
// when the server's copy takes its place).
const openedAt = Date.now()
const arrived = (m: Message) => (m.local ? m.local.state === 'sending' : Date.parse(m.created_at ?? '') > openedAt && !(m.direction === 'out' && !!m.sent_by && m.sent_by === session.user?.id))
const asNote = (m: unknown) => (m as { note: Note }).note
const memberName = (id?: string | null) => (id ? (id === session.user?.id ? t('inbox.youName') : props.members.find((m) => m.user_id === id)?.name ?? t('inbox.teammate')) : null)
const assignee = computed(() => memberName(props.conversation.assignee_id))
const canReply = computed(() => props.can('inbox.conversations.reply'))
const canNote = computed(() => props.can('inbox.notes.create'))
// The team as people to mention and to name: yourself is "You" in labels, your own name in a mention list.
const people = computed<Person[]>(() => props.members.filter((m): m is { user_id: string; name: string } => !!m.user_id && !!m.name).map((m) => ({ id: m.user_id, name: m.name })))
const mentionedIn = (n: Note) => people.value.filter((p) => n.mentions.includes(p.id))
const presentNames = computed(() => ({
  typing: (props.presence?.typing ?? []).map((id) => memberName(id) ?? t('inbox.teammate')),
  viewing: (props.presence?.viewing ?? []).map((id) => memberName(id) ?? t('inbox.teammate')),
}))
const priority = computed(() => (props.conversation.priority ?? 'none') as Priority)
const tagIds = computed(() => (props.conversation.tags ?? []).map((x) => x.id))
const tagging = ref(false)
function applyTags(ids: string[]) {
  emit('tags', ids)
  tagging.value = false
}
const snoozedUntil = computed(() => (props.conversation.snoozed_until && Date.parse(props.conversation.snoozed_until) > Date.now() ? untilLabel(props.conversation.snoozed_until, locale.value, props.timeZone ?? 'Africa/Cairo') : ''))
// The customer's language (their last message, else their country): their templates come first.
const language = computed(() => {
  const last = props.messages.find((m) => m.direction === 'in')
  const text = last ? messageView(last.type ?? '', last.content as Record<string, unknown> | null).text : null
  return customerLanguage(text, props.conversation.contact?.phone, locale.value)
})
// What a template's first values start from: the customer's name and their open order's number.
const templateValues = computed(() => [props.conversation.contact?.name ?? '', openOrder.value ? orderNo(openOrder.value.number) : ''])
// A payment link for the open order (feature `payment_links`): sent in the chat, so WhatsApp only.
const { optIn } = useFeatures()
const paying = ref(false)
const payable = computed(() => (openOrder.value && ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship'].includes(openOrder.value.status) ? openOrder.value : null))
const showingProducts = ref(false)
const canProducts = computed(() => canReply.value && channel.value === 'whatsapp' && optIn('chat_commerce') && optIn('interactive_messages') && props.can('commerce.catalog.view'))
const canPay = computed(() => canReply.value && channel.value === 'whatsapp' && optIn('payment_links') && props.can('payments.links.create') && !!payable.value)
const canAssignOthers = computed(() => props.can('inbox.conversations.assign') && props.members.length > 0)
// The order the bar is about: the open one, else one whose change request waits for a decision.
const openOrder = computed(() => props.orders?.find((o) => ['new', 'confirming', 'awaiting_deposit'].includes(o.status)) ?? props.orders?.find((o) => needsDecision(o.change_request)) ?? props.orders?.find((o) => o.id === confirmed.value) ?? props.orders?.find((o) => o.delivery?.status === 'failed_attempt' && o.status === 'shipped') ?? null)
const failedDelivery = computed(() => openOrder.value?.delivery?.status === 'failed_attempt')
const step = computed(() => nextStep(openOrder.value))

// Keep the newest message in view when it arrives, unless the user scrolled up to read history.
const scroller = ref<HTMLElement | null>(null)
const nearBottom = ref(true)
let lastTop = 0
function onScroll() {
  const el = scroller.value
  if (!el) return
  // only scrolling up leaves the bottom: content that grew under the reader (a photo, late text) does not
  const atBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 120
  if (atBottom) nearBottom.value = true
  else if (el.scrollTop < lastTop) nearBottom.value = false
  lastTop = el.scrollTop
  if (el.scrollTop < 80) older()
}
/** Asks for the page before; when it is there, what was being read stays where it was on the screen. */
function older() {
  if (props.hasOlder && !props.loadingOlder) emit('older')
}
let before: { height: number; top: number } | null = null
watch(() => props.messages.at(-1)?.id, () => {
  const el = scroller.value
  before = el && !nearBottom.value ? { height: el.scrollHeight, top: el.scrollTop } : null
}, { flush: 'pre' })
watch(() => props.messages.at(-1)?.id, () => {
  if (before && scroller.value) scroller.value.scrollTop = before.top + scroller.value.scrollHeight - before.height
  before = null
}, { flush: 'post' })
watch(() => [props.messages[0]?.id, props.notes?.[0]?.id], async () => {
  await nextTick()
  if (nearBottom.value && scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
})
watch(() => props.conversation.id, async () => {
  nearBottom.value = true
  await nextTick()
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
}, { immediate: true })

// What is around or inside the log may change its height after it opened (the suggested reply, a photo, a teammate's
// notice): someone reading the newest message keeps reading it.
let sizes: ResizeObserver | undefined
onMounted(() => {
  if (typeof ResizeObserver !== 'function' || !scroller.value) return
  sizes = new ResizeObserver(() => nearBottom.value && toBottom())
  sizes.observe(scroller.value)
  if (log.value) sizes.observe(log.value)
})
onBeforeUnmount(() => sizes?.disconnect())
const log = ref<HTMLElement | null>(null)

const composer = ref<{ focus: () => void; focusNote: () => unknown } | null>(null)
const tools = ref<HTMLElement | null>(null)
/** Keyboard shortcuts: press a tool's button (S snooze, P priority), or open the tag picker (T). False: nothing to act on. */
function openTool(tool: 'snooze' | 'priority' | 'tags') {
  if (!canReply.value) return false
  if (tool === 'tags') return void (tagging.value = true)
  // priority lives in the "More" menu; snooze is its own button (or "Wake up" while snoozed)
  const button = tools.value?.querySelector<HTMLElement>(`[data-tool="${tool}"]`)
  if (!button) return false
  button.click()
}
function toBottom() {
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
}
defineExpose({ focusComposer: () => composer.value?.focus(), focusNote: () => composer.value?.focusNote(), toBottom, openTool })
</script>

<template>
  <section ref="tools" class="flex min-h-0 min-w-0 flex-1 flex-col bg-surface" :aria-label="t('inbox.chatWith', { name })">
    <!-- Header: who, on which channel, then assign, snooze, close and the rest -->
    <header class="flex min-h-topbar shrink-0 items-center gap-2 border-b border-line px-2.5 py-2 md:gap-2.5 md:px-3.5">
      <UiButton class="md:hidden" data-view-focus="chat" icon="arrowStart" :label="t('inbox.backToList')" variant="ghost" size="sm" @click="emit('back')" />
      <UiAvatar :id="conversation.contact?.id" :name="name" />
      <div class="min-w-0 flex-1">
        <component :is="headingTag ?? 'h2'" class="truncate font-semibold"><bdi>{{ name }}</bdi></component>
        <p class="flex min-w-0 items-center gap-1 truncate text-caption text-muted">
          <ChannelIcon :channel="channel" :size="12" /><span class="shrink-0">{{ t(`inbox.channel.${channel}`) }}</span>
          <template v-if="line"><span aria-hidden="true">·</span><bdi class="truncate">{{ line }}</bdi></template>
          <template v-else-if="conversation.contact?.phone"><span aria-hidden="true">·</span><span class="truncate" dir="ltr">{{ formatPhone(conversation.contact.phone) }}</span></template>
        </p>
      </div>

      <!-- who holds it -->
      <UiMenu v-if="canAssignOthers" :label="t('inbox.assign')" placement="end" width="w-64">
        <template #trigger="{ toggle, attrs }">
          <UiButton variant="secondary" size="sm" class="max-md:hidden" data-assign v-bind="attrs" @click="toggle">
            <UiAvatar v-if="conversation.assignee_id" :id="conversation.assignee_id" :name="assignee ?? '?'" size="xs" class="-ms-1 !size-5" />
            <UiIcon v-else name="user" :size="15" />
            <span class="max-w-28 truncate">{{ assignee ?? t('inbox.unassigned') }}</span><UiIcon name="chevronDown" :size="14" />
          </UiButton>
        </template>
        <template #default="{ close }">
          <UiMenuItem v-for="m in members" :key="m.user_id" :checked="m.user_id === conversation.assignee_id" @click="emit('assign', m.user_id ?? null); close()">
            <template #icon><UiAvatar :id="m.user_id" :name="m.name ?? '?'" size="xs" /></template>
            <span dir="auto">{{ m.user_id === session.user?.id ? t('inbox.youName') : m.name }}</span>
          </UiMenuItem>
          <template v-if="conversation.assignee_id">
            <UiMenuDivider />
            <UiMenuItem icon="x" @click="emit('assign', null); close()">{{ t('inbox.unassign') }}</UiMenuItem>
          </template>
        </template>
      </UiMenu>
      <UiButton v-else-if="canReply && conversation.assignee_id !== session.user?.id" variant="secondary" size="sm" class="max-md:hidden" @click="emit('assign', session.user?.id ?? null)">
        <UiIcon name="user" :size="15" />{{ t('inbox.assignMe') }}
      </UiButton>
      <span v-else-if="assignee" class="text-caption text-muted max-md:hidden">{{ assignee }}</span>

      <template v-if="canReply">
        <UiButton v-if="snoozedUntil" variant="secondary" size="sm" class="max-md:hidden" data-tool="snooze" @click="emit('unsnooze')"><UiIcon name="bell" :size="15" />{{ t('inbox.snooze.wake') }}</UiButton>
        <SnoozeMenu v-else-if="conversation.status === 'open'" compact placement="end" :time-zone="timeZone ?? 'Africa/Cairo'" @pick="emit('snooze', $event)" />
        <UiTooltip v-if="conversation.status === 'open'" :text="t('inbox.close')" keys="E" class="max-md:hidden">
          <UiButton variant="secondary" size="sm" data-close @click="emit('status', 'closed')"><UiIcon name="check" :size="15" />{{ t('inbox.close') }}</UiButton>
        </UiTooltip>
        <UiButton v-else variant="secondary" size="sm" class="max-md:hidden" @click="emit('status', 'open')">{{ t('inbox.reopen') }}</UiButton>
      </template>
      <UiButton v-if="!desk" variant="ghost" size="sm" icon="sidebarEnd" data-customer-open :label="t('inbox.customerInfo')" @click="emit('customer')" />

      <UiMenu v-if="canReply || canCreateOrder || (canAssignOthers && !md)" :label="t('inbox.more')" placement="end" width="w-60">
        <template #trigger="{ toggle, attrs }">
          <UiButton variant="ghost" size="sm" icon="more" :label="t('inbox.more')" data-tool="priority" v-bind="attrs" @click="toggle" />
        </template>
        <template #default="{ close }">
          <template v-if="canReply">
            <!-- a phone: what the header has no room for -->
            <UiMenuItem v-if="!canAssignOthers && conversation.assignee_id !== session.user?.id" class="md:hidden" icon="user" @click="emit('assign', session.user?.id ?? null); close()">{{ t('inbox.assignMe') }}</UiMenuItem>
            <UiMenuItem v-if="conversation.status === 'open'" class="md:hidden" icon="check" @click="emit('status', 'closed'); close()">{{ t('inbox.close') }}</UiMenuItem>
            <UiMenuItem v-else class="md:hidden" icon="undo" @click="emit('status', 'open'); close()">{{ t('inbox.reopen') }}</UiMenuItem>
            <UiMenuItem v-if="snoozedUntil" class="md:hidden" icon="bell" @click="emit('unsnooze'); close()">{{ t('inbox.snooze.wake') }}</UiMenuItem>
            <UiMenuItem icon="tag" keys="T" data-tool="tags" @click="close(false); tagging = true">{{ t(conversation.tags?.length ? 'inbox.tags.change' : 'inbox.tags.add') }}</UiMenuItem>
          </template>
          <UiMenuItem v-if="canCreateOrder" icon="plus" keys="N" data-create-order @click="emit('createOrder'); close()">{{ t('ops.chatOrder.action') }}</UiMenuItem>
          <template v-if="canReply">
            <UiMenuDivider />
            <p class="px-2.5 pt-1 pb-0.5 text-caption text-muted">{{ t('inbox.priority.label') }}</p>
            <UiMenuItem v-for="p in PRIORITY_LIST" :key="p" :icon="PRIORITY_STYLE[p].icon" :checked="priority === p" @click="emit('priority', p); close()">{{ t(`inbox.priority.${p}`) }}</UiMenuItem>
          </template>
          <!-- a phone: whose it is (the header's own menu from 768 px) -->
          <template v-if="canAssignOthers && !md">
            <UiMenuDivider />
            <p class="px-2.5 pt-1 pb-0.5 text-caption text-muted">{{ t('inbox.assign') }}</p>
            <div class="relative max-h-52 overflow-y-auto" data-assign-phone>
              <UiMenuItem v-for="m in members" :key="m.user_id" :checked="m.user_id === conversation.assignee_id" @click="emit('assign', m.user_id ?? null); close()">
                <template #icon><UiAvatar :id="m.user_id" :name="m.name ?? '?'" size="xs" /></template>
                <span dir="auto">{{ m.user_id === session.user?.id ? t('inbox.youName') : m.name }}</span>
              </UiMenuItem>
              <UiMenuItem v-if="conversation.assignee_id" icon="x" @click="emit('assign', null); close()">{{ t('inbox.unassign') }}</UiMenuItem>
            </div>
          </template>
        </template>
      </UiMenu>
      <TagPicker v-model="tagging" :tags="tags ?? []" :selected="tagIds" :can-manage="canManageTags" @apply="applyTags" @created="emit('tagsCreated')" />
    </header>

    <!-- What is set on it: priority, snoozed until, tags. Nothing set, no line. -->
    <div v-if="conversation.tags?.length || snoozedUntil || priority !== 'none' || conversation.status === 'closed'" class="flex shrink-0 flex-wrap items-center gap-1.5 border-b border-line-soft px-3.5 py-1.5" data-chat-tools>
      <UiChip v-if="conversation.status === 'closed'" tone="mute">{{ t('inbox.closed') }}</UiChip>
      <UiChip v-if="priority !== 'none'" :tone="priority === 'urgent' ? 'bad' : priority === 'high' ? 'warn' : 'mute'" :icon="PRIORITY_STYLE[priority].icon">{{ t(`inbox.priority.${priority}`) }}</UiChip>
      <UiChip v-if="snoozedUntil" tone="mute" icon="clock">{{ t('inbox.snooze.snoozedUntil') }} <span dir="ltr">{{ snoozedUntil }}</span></UiChip>
      <InboxTagChip v-for="tag in conversation.tags ?? []" :key="tag.id" :tag="tag" />
    </div>

    <!-- The open order, with its next step -->
    <div v-if="openOrder" class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b px-3.5 py-2.5" :class="failedDelivery ? 'border-danger/20 bg-danger-bg' : 'border-indigo/15 bg-surface-selected'" data-order-bar>
      <span v-if="failedDelivery" class="grid size-9 shrink-0 place-items-center rounded-card border border-danger/20 bg-surface text-danger max-sm:hidden"><UiIcon name="truck" :size="18" /></span>
      <BrandMark v-else tone="tile" :size="36" class="max-sm:hidden" />
      <div class="min-w-0 flex-1 max-md:basis-40">
        <p class="font-semibold">
          <NuxtLink :to="`/orders/${openOrder.id}`" class="hover:underline">{{ t('order.title', { n: `#${orderNo(openOrder.number)}` }) }}</NuxtLink>
          <span class="font-normal"> · <span dir="ltr">{{ formatMoney(openOrder.total, locale) }}</span></span>
        </p>
        <p class="text-caption" :class="failedDelivery ? 'text-danger' : step === 'fix_address' || step === 'review_change' || openOrder.status === 'awaiting_deposit' ? 'text-warning' : 'text-muted'">
          {{ failedDelivery ? t('ops.delivery.failed_attempt') : step ? t(`order.next.${step}`) : t(`order.status.${openOrder.status}`) }}
        </p>
      </div>
      <UiTrikChip v-if="confirmed === openOrder.id || openOrder.status === 'confirmed'" :playing="trikd.phase.value !== 'idle' || openOrder.status === 'confirmed'" before-tone="info"><template #before>{{ t(`order.status.${openOrder.status}`) }}</template></UiTrikChip>
      <DeliveryChip v-else-if="!failedDelivery" :status="openOrder.delivery?.status" />
      <UiButton v-if="step === 'review_change'" size="sm" :to="`/orders/${openOrder.id}`">{{ t('ops.change.review') }}</UiButton>
      <UiButton v-else-if="step === 'fix_address' && can('orders.orders.update')" size="sm" :to="{ path: `/orders/${openOrder.id}`, query: { edit: 'address' } }">{{ t('orders.fixAddress') }}</UiButton>
      <UiButton v-else-if="failedDelivery" size="sm" variant="secondary" :to="`/orders/${openOrder.id}`">{{ t('inbox.order.open') }}</UiButton>
      <template v-else-if="can('orders.orders.confirm') && step === 'confirm'">
        <UiButton
          v-if="canResendConfirmation(openOrder)"
          size="sm"
          variant="secondary"
          :loading="busyOrder?.id === openOrder.id && busyOrder.action === 'resend'"
          :disabled="!!busyOrder"
          @click="emit('orderAction', openOrder, 'resend')"
        >
          {{ t('ops.next.resend') }}
        </UiButton>
        <UiButton size="sm" :disabled="!!busyOrder" data-confirm-order @click="confirmOrder(openOrder)">{{ t('order.confirm') }}</UiButton>
      </template>
    </div>

    <!-- Messages -->
    <div ref="scroller" class="relative min-h-0 flex-1 overflow-y-auto px-3.5 py-3 contain-strict [overflow-anchor:none] md:px-5" role="log" aria-live="polite" :aria-label="t('inbox.messages')" @scroll.passive="onScroll">
     <div ref="log">
      <div v-if="hasOlder" class="flex justify-center py-1">
        <UiButton variant="ghost" size="sm" :loading="loadingOlder" @click="nearBottom = false; older()">{{ t('inbox.older') }}</UiButton>
      </div>
      <template v-for="g in groups" :key="g.day">
        <p class="my-3 text-center text-caption text-muted">{{ dayLabel(g.day, locale, { today: t('inbox.today'), yesterday: t('inbox.yesterday') }) }}</p>
        <ul class="space-y-3.5">
          <li v-for="m in g.items" :key="m.id">
            <p v-if="isOrderMark(m)" class="text-center text-caption text-muted">
              <NuxtLink :to="`/orders/${m.order.id}`" class="relative inline-flex items-center gap-1.5 font-medium text-indigo hit-44 hover:underline">
                <UiIcon name="orders" :size="13" />{{ t('ops.chatOrder.mark', { n: orderNo(m.order.number) }) }}
              </NuxtLink>
            </p>
            <OrderEventLine v-else-if="isEventMark(m)" :event="m.event" :currency="currencyOf(m.event.order_id)" :actor-name="memberName(m.event.actor_id)" />
            <p v-else-if="isPaymentMark(m)" class="flex justify-center"><PaymentCard :payment="m.payment" /></p>
            <NoteBubble
              v-else-if="isNoteMark(m)"
              :note="asNote(m)"
              :author-name="memberName(asNote(m).author_id) ?? t('inbox.teammate')"
              :mine="asNote(m).author_id === session.user?.id && canNote"
              :can-delete-any="canNote && can('inbox.notes.delete_any')"
              :mentioned="mentionedIn(asNote(m))"
              :save="editNote ?? (async () => false)"
              @remove="emit('removeNote', $event)"
            />
            <template v-else>
              <MessageBubble :message="asMessage(m)" :fresh="arrived(asMessage(m))" :contact-name="name" :contact-id="conversation.contact?.id" :sender-name="asMessage(m).direction === 'out' ? memberName(asMessage(m).sent_by) : null" @retry="emit('retry', $event)" @discard="emit('discard', $event)" />
              <PaymentCard v-if="carried.has(asMessage(m).id ?? '')" class="mt-1.5 md:ms-9" :payment="carried.get(asMessage(m).id ?? '')!" />
            </template>
          </li>
        </ul>
      </template>
      <UiEmptyState v-if="!messages.length && !notes?.length" icon="inbox" :title="t('inbox.noMessages')" />
     </div>
    </div>

    <ChatComposer
      ref="composer"
      :conversation="conversation"
      :can-reply="canReply"
      :can-note="canNote"
      :save-note="saveNote"
      :people="people"
      :presence="presentNames"
      :collision="collision"
      :can-templates="can('whatsapp.templates.view')"
      :can-create-order="canCreateOrder"
      :can-assist="can('ai.assist.use')"
      :can-payment-link="canPay"
      :can-products="canProducts"
      :mine="!!session.user?.id && conversation.assignee_id === session.user.id"
      :template-values="templateValues"
      :language="language"
      :just-closed="justClosed"
      :send-template="sendTemplate"
      @typing="emit('typing', $event)"
      @send-anyway="(text, file) => emit('sendAnyway', text, file)"
      @review="emit('review')"
      @window-closed="emit('windowClosed')"
      @send="(text, file) => emit('send', text, file)"
      @payment-link="paying = true"
      @products="showingProducts = true"
      @create-order="emit('createOrder')"
      @take-over="emit('assign', session.user?.id ?? null)"
    />
    <ChatProducts v-if="canProducts && conversation.id" v-model="showingProducts" :conversation-id="conversation.id" :language="language" :catalogue="!!numberById(conversation.number_id)?.catalog_id" @window-closed="emit('windowClosed')" />
    <PaymentLinkDialog v-if="canPay" v-model="paying" :order="payable" />
  </section>
</template>
