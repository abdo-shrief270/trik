<script setup lang="ts">
import type { Conversation, Order } from '../composables/useInbox'
import type { Team } from '~/composables/useTeams'

const props = defineProps<{
  conversation: Conversation
  orders: Order[] | null
  ordersHidden: boolean
  canConfirm: boolean
  canUpdate?: boolean
  canCreateOrder?: boolean
  busyOrder: { id: string; action: 'confirm' | 'cancel' | 'resend' } | null
  /** `h1` when the panel is the whole screen (a phone), else `h2`. */
  headingTag?: 'h1' | 'h2'
  /** Teams this person can see (#84), whether they may move the conversation, and how to name a teammate. */
  teams?: Team[]
  canMoveTeam?: boolean
  nameOf?: (id?: string | null) => string | null
}>()
const emit = defineEmits<{ orderAction: [Order, 'confirm' | 'cancel' | 'resend']; back: []; createOrder: []; team: [string | null] }>()
const { t } = useI18n()

const name = computed(() => props.conversation.contact?.name || formatPhone(props.conversation.contact?.phone))
const unhappy = useUnhappyReviews()
const isUnhappy = computed(() => !!props.conversation.contact?.id && unhappy.value.includes(props.conversation.contact.id))
// the customer's value from the contacts API (#61, #74): when it is there, it replaces the counts of the loaded orders
const hasValue = ref(false)
const stats = computed(() => {
  const list = props.orders ?? []
  return {
    total: list.length,
    delivered: list.filter((o) => o.status === 'delivered').length,
    refused: list.filter((o) => o.status === 'returned').length,
  }
})
</script>

<template>
  <aside class="shrink-0 overflow-y-auto border-s border-line bg-surface 2xl:w-[340px]" :aria-label="t('inbox.customer')">
    <!-- Below 2xl the panel takes the chat's place: a way back -->
    <div class="sticky top-0 z-sticky flex items-center gap-2 border-b border-line bg-surface px-3 py-2 2xl:hidden">
      <UiButton variant="ghost" size="sm" data-view-focus="customer" @click="emit('back')"><UiIcon name="arrowStart" :size="16" />{{ t('inbox.backToChat') }}</UiButton>
    </div>
    <section class="border-b border-line p-4 md:p-5">
      <div class="flex items-center gap-3">
        <UiAvatar :id="conversation.contact?.id" :name="name" size="lg" />
        <div class="min-w-0">
          <component :is="headingTag ?? 'h2'" class="truncate text-title font-bold" dir="auto">{{ name }}</component>
          <p class="text-sm text-muted" dir="ltr">{{ formatPhone(conversation.contact?.phone) }}</p>
        </div>
      </div>
      <ConversationSourceChip v-if="conversation.id" :conversation-id="conversation.id" />
      <dl v-if="!ordersHidden && !hasValue" class="mt-5 grid grid-cols-3 gap-2 text-center">
        <div class="rounded-control bg-paper px-2 py-3"><dd class="text-xl font-bold tabular-nums">{{ stats.total }}</dd><dt class="text-xs text-muted">{{ t('inbox.stats.orders') }}</dt></div>
        <div class="rounded-control bg-paper px-2 py-3"><dd class="text-xl font-bold tabular-nums">{{ stats.delivered }}</dd><dt class="text-xs text-muted">{{ t('inbox.stats.delivered') }}</dt></div>
        <div class="rounded-control px-2 py-3" :class="stats.refused ? 'bg-danger-bg text-danger' : 'bg-paper'"><dd class="text-xl font-bold tabular-nums">{{ stats.refused }}</dd><dt class="text-xs" :class="stats.refused ? '' : 'text-muted'">{{ t('inbox.stats.refused') }}</dt></div>
      </dl>
    </section>

    <UiAlert v-if="isUnhappy" tone="danger" class="m-4" :title="t('ops.review.unhappyTitle')">{{ t('ops.review.unhappyBody') }}</UiAlert>

    <ContactInboxSummary :conversation-id="conversation.id" @loaded="hasValue = !!$event?.contact.value" />

    <AssignmentTimeline
      v-if="conversation.id"
      :conversation-id="conversation.id"
      :assignee-id="conversation.assignee_id"
      :team-id="conversation.team_id"
      :source="conversation.assignment_source"
      :teams="teams ?? []"
      :can-move="!!canMoveTeam"
      :name-of="nameOf ?? (() => null)"
      @team="emit('team', $event)"
    />

    <ContactConsent :contact-id="conversation.contact?.id" />

    <section class="space-y-3 p-4 md:p-5" :aria-label="t('inbox.orders')">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-semibold text-muted">{{ t('inbox.orders') }}</h3>
        <UiButton v-if="canCreateOrder" size="sm" variant="secondary" @click="emit('createOrder')"><UiIcon name="plus" :size="15" />{{ t('ops.chatOrder.action') }}</UiButton>
      </div>
      <p v-if="ordersHidden" class="text-body text-muted">{{ t('inbox.ordersHidden') }}</p>
      <template v-else-if="orders === null">
        <UiSkeleton class="h-40 w-full !rounded-card" />
      </template>
      <p v-else-if="!orders.length" class="text-body text-muted">{{ t('inbox.noOrders') }}</p>
      <OrderCard
        v-for="(o, i) in orders"
        :key="o.id"
        :order="o"
        :can-confirm="canConfirm"
        :can-update="canUpdate"
        :compact="i > 0"
        :busy="busyOrder?.id === o.id ? busyOrder.action : null"
        @confirm="emit('orderAction', $event, 'confirm')"
        @cancel="emit('orderAction', $event, 'cancel')"
        @resend="emit('orderAction', $event, 'resend')"
      />
    </section>
  </aside>
</template>
