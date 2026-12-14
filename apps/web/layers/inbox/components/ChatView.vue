<script setup lang="ts">
import type { Conversation, Message, Order } from '../composables/useInbox'
import { groupByDay, isOrderMark, messageView, orderTone, withOrderMarks } from '../utils/inbox'
import { canResendConfirmation, needsDecision, nextStep } from '../../orders/utils/ops'
import { customerLanguage, type TemplatePayload } from '../utils/templates'

const props = defineProps<{
  conversation: Conversation
  messages: Message[]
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
  send: [string]
  retry: [Message]
  discard: [Message]
  older: []
  assign: [string | null]
  status: ['open' | 'closed']
  orderAction: [Order, 'confirm' | 'cancel' | 'resend']
  createOrder: []
  /** Phone: back to the list. */
  back: []
  /** Below `2xl`: show the customer and their orders. */
  customer: []
}>()
const { t, locale } = useI18n()
const session = useSessionStore()

const name = computed(() => props.conversation.contact?.name || formatPhone(props.conversation.contact?.phone))
// Messages, and the orders created from this chat where they happened.
const groups = computed(() => groupByDay(withOrderMarks(props.messages, props.orders, props.conversation.id, props.hasOlder)))
const asMessage = (m: unknown) => m as Message
const memberName = (id?: string | null) => (id ? (id === session.user?.id ? t('inbox.youName') : props.members.find((m) => m.user_id === id)?.name ?? t('inbox.teammate')) : null)
const assignee = computed(() => memberName(props.conversation.assignee_id))
const canReply = computed(() => props.can('inbox.conversations.reply'))
// The customer's language (their last message, else their country): their templates come first.
const language = computed(() => {
  const last = props.messages.find((m) => m.direction === 'in')
  const text = last ? messageView(last.type ?? '', last.content as Record<string, unknown> | null).text : null
  return customerLanguage(text, props.conversation.contact?.phone, locale.value)
})
const canAssignOthers = computed(() => props.can('inbox.conversations.assign') && props.members.length > 0)
// The order the bar is about: the open one, else one whose change request waits for a decision.
const openOrder = computed(() => props.orders?.find((o) => ['new', 'confirming', 'awaiting_deposit'].includes(o.status)) ?? props.orders?.find((o) => needsDecision(o.change_request)) ?? null)
const step = computed(() => nextStep(openOrder.value))

// Keep the newest message in view when it arrives, unless the user scrolled up to read history.
const scroller = ref<HTMLElement | null>(null)
const nearBottom = ref(true)
function onScroll() {
  const el = scroller.value
  if (!el) return
  nearBottom.value = el.scrollHeight - el.scrollTop - el.clientHeight < 120
  if (el.scrollTop < 80 && props.hasOlder && !props.loadingOlder) {
    const before = el.scrollHeight
    emit('older')
    // keep the reading position once older messages are prepended
    const stop = watch(() => props.messages.length, async () => {
      await nextTick()
      el.scrollTop += el.scrollHeight - before
      stop()
    })
  }
}
watch(() => props.messages[0]?.id, async () => {
  await nextTick()
  if (nearBottom.value && scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
})
watch(() => props.conversation.id, async () => {
  nearBottom.value = true
  await nextTick()
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
}, { immediate: true })

const composer = ref<{ focus: () => void } | null>(null)
function toBottom() {
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
}
defineExpose({ focusComposer: () => composer.value?.focus(), toBottom })
</script>

<template>
  <section class="flex min-w-0 flex-1 flex-col" :aria-label="t('inbox.chatWith', { name })">
    <!-- Header -->
    <header class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line bg-surface px-3 py-2.5 md:px-5 md:py-3">
      <div class="flex min-w-0 flex-1 items-center gap-2 md:gap-3">
        <UiButton class="md:hidden" data-view-focus="chat" icon="arrowStart" :label="t('inbox.backToList')" variant="ghost" size="sm" @click="emit('back')" />
        <UiAvatar :id="conversation.contact?.id" :name="name" />
        <div class="min-w-0 flex-1">
          <component :is="headingTag ?? 'h2'" class="truncate font-bold" dir="auto">{{ name }}</component>
          <p class="truncate text-sm text-muted" dir="ltr">{{ formatPhone(conversation.contact?.phone) }}</p>
        </div>
        <UiButton class="2xl:hidden" variant="ghost" size="sm" :aria-label="t('inbox.customerInfo')" @click="emit('customer')">
          <UiIcon name="user" :size="16" /><span class="max-sm:sr-only">{{ t('inbox.customer') }}</span>
        </UiButton>
      </div>

      <div class="flex flex-wrap items-center gap-2 max-md:w-full max-md:[&>*]:flex-1">
      <UiMenu v-if="canAssignOthers" :label="t('inbox.assign')" placement="end" width="w-64">
        <template #trigger="{ toggle, attrs }">
          <UiButton variant="secondary" size="sm" v-bind="attrs" @click="toggle">
            <UiIcon name="user" :size="16" />{{ assignee ?? t('inbox.unassigned') }}<UiIcon name="chevronDown" :size="14" />
          </UiButton>
        </template>
        <template #default="{ close }">
          <button
            v-for="m in members"
            :key="m.user_id"
            type="button"
            role="menuitem"
            class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-start hover:bg-paper focus:bg-paper focus:outline-none"
            @click="emit('assign', m.user_id ?? null); close()"
          >
            <UiAvatar :id="m.user_id" :name="m.name ?? '?'" size="sm" />
            <span class="flex-1 truncate">{{ m.user_id === session.user?.id ? t('inbox.youName') : m.name }}</span>
            <UiIcon v-if="m.user_id === conversation.assignee_id" name="check" :size="16" class="text-indigo" />
          </button>
          <button
            v-if="conversation.assignee_id"
            type="button"
            role="menuitem"
            class="mt-1 flex w-full items-center gap-3 rounded-lg border-t border-line px-3 py-2 text-start text-muted hover:bg-paper focus:bg-paper focus:outline-none"
            @click="emit('assign', null); close()"
          >
            <UiIcon name="x" :size="16" />{{ t('inbox.unassign') }}
          </button>
        </template>
      </UiMenu>
      <UiButton
        v-else-if="canReply && conversation.assignee_id !== session.user?.id"
        variant="secondary"
        size="sm"
        @click="emit('assign', session.user?.id ?? null)"
      >
        <UiIcon name="user" :size="16" />{{ t('inbox.assignMe') }}
      </UiButton>
      <span v-else-if="assignee" class="text-sm text-muted">{{ assignee }}</span>

      <UiButton v-if="canCreateOrder" variant="secondary" size="sm" data-create-order @click="emit('createOrder')">
        <UiIcon name="plus" :size="16" />{{ t('ops.chatOrder.action') }}
      </UiButton>
      <UiButton v-if="canReply && conversation.status === 'open'" variant="secondary" size="sm" @click="emit('status', 'closed')">
        <UiIcon name="check" :size="16" />{{ t('inbox.close') }}
      </UiButton>
      <UiButton v-else-if="canReply" variant="secondary" size="sm" @click="emit('status', 'open')">{{ t('inbox.reopen') }}</UiButton>
      </div>
    </header>

    <!-- The open order, with its next step -->
    <div v-if="openOrder" class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-indigo/15 bg-indigo-soft/60 px-3 py-2.5 md:px-5 md:py-3">
      <BrandMark :size="30" class="max-sm:hidden" />
      <div class="min-w-0 flex-1">
        <p class="font-semibold"><span dir="ltr">#{{ orderNo(openOrder.number) }}</span> · <span dir="ltr">{{ formatMoney(openOrder.total, locale) }}</span></p>
        <p class="text-sm" :class="step === 'fix_address' || step === 'review_change' ? 'text-warning' : 'text-muted'">
          {{ step ? t(`order.next.${step}`) : t(`order.status.${openOrder.status}`) }}
        </p>
      </div>
      <UiBadge v-if="needsDecision(openOrder.change_request)" tone="warning">{{ t('ops.change.badge') }}</UiBadge>
      <UiBadge :tone="orderTone(openOrder.status)">{{ t(`order.status.${openOrder.status}`) }}</UiBadge>
      <DeliveryChip :status="openOrder.delivery?.status" />
      <UiButton v-if="step === 'review_change'" size="sm" :to="`/orders/${openOrder.id}`">{{ t('ops.change.review') }}</UiButton>
      <UiButton v-else-if="step === 'fix_address' && can('orders.orders.update')" size="sm" :to="{ path: `/orders/${openOrder.id}`, query: { edit: 'address' } }">{{ t('orders.fixAddress') }}</UiButton>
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
        <UiButton
          size="sm"
          :loading="busyOrder?.id === openOrder.id && busyOrder.action === 'confirm'"
          :disabled="!!busyOrder"
          @click="emit('orderAction', openOrder, 'confirm')"
        >
          {{ t('order.confirm') }}
        </UiButton>
      </template>
    </div>

    <!-- Messages -->
    <div ref="scroller" class="flex-1 overflow-y-auto px-3 py-4 md:px-5" role="log" aria-live="polite" :aria-label="t('inbox.messages')" @scroll.passive="onScroll">
      <div v-if="hasOlder" class="flex justify-center py-2">
        <UiButton variant="ghost" size="sm" :loading="loadingOlder" @click="emit('older')">{{ t('inbox.older') }}</UiButton>
      </div>
      <template v-for="g in groups" :key="g.day">
        <p class="my-4 text-center text-sm font-medium text-muted">
          <span class="rounded-chip bg-surface px-3 py-1 shadow-1">{{ dayLabel(g.day, locale, { today: t('inbox.today'), yesterday: t('inbox.yesterday') }) }}</span>
        </p>
        <ul class="space-y-3">
          <li v-for="m in g.items" :key="m.id">
            <p v-if="isOrderMark(m)" class="text-center text-sm text-muted">
              <NuxtLink :to="`/orders/${m.order.id}`" class="relative inline-flex items-center gap-1.5 rounded-chip border border-line bg-surface px-3 py-1 font-medium text-indigo hit-44 hover:underline">
                <UiIcon name="orders" :size="14" />{{ t('ops.chatOrder.mark', { n: orderNo(m.order.number) }) }}
              </NuxtLink>
            </p>
            <MessageBubble v-else :message="asMessage(m)" :sender-name="asMessage(m).direction === 'out' ? memberName(asMessage(m).sent_by) : null" @retry="emit('retry', $event)" @discard="emit('discard', $event)" />
          </li>
        </ul>
      </template>
      <UiEmptyState v-if="!messages.length" icon="inbox" :title="t('inbox.noMessages')" />
    </div>

    <ChatComposer
      ref="composer"
      :conversation="conversation"
      :can-reply="canReply"
      :can-templates="can('whatsapp.templates.view')"
      :language="language"
      :just-closed="justClosed"
      :send-template="sendTemplate"
      @send="emit('send', $event)"
    />
  </section>
</template>
