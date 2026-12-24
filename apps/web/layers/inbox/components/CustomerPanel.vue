<script setup lang="ts">
import type { Conversation, Note, Order } from '../composables/useInbox'
import type { InboxTag } from '../composables/useInboxTools'
import type { Team } from '~/composables/useTeams'
import type { ContactProfile } from '../../contacts/utils/customers'
import { canResendConfirmation, nextStep } from '../../orders/utils/ops'
import { BLOCK_PERMISSION, FLAG_PERMISSION, isBlocked, teamFlag } from '../utils/customerSafety'
import { noteParts, type Person } from '../utils/tools'

/**
 * The customer beside the chat (W1's end panel; the whole screen on a phone, X3): who they are and what they are
 * worth, their open order with its risk, profit and delivery, earlier orders, who holds the conversation, tags,
 * notes and consent. Each block needs its own permission and feature; one that is off is left out.
 */
const props = defineProps<{
  conversation: Conversation
  orders: Order[] | null
  ordersHidden: boolean
  canConfirm: boolean
  canUpdate?: boolean
  canCreateOrder?: boolean
  canReply?: boolean
  canNote?: boolean
  busyOrder: { id: string; action: 'confirm' | 'cancel' | 'resend' } | null
  /** `h1` when the panel is the whole screen (a phone), else `h2`. */
  headingTag?: 'h1' | 'h2'
  /** Teams this person can see (#84), whether they may move the conversation, and how to name a teammate. */
  teams?: Team[]
  canMoveTeam?: boolean
  nameOf?: (id?: string | null) => string | null
  notes?: Note[]
  people?: Person[]
  tags?: InboxTag[]
  canManageTags?: boolean
  /** A phone: the panel is the page, with its own way back. */
  page?: boolean
  /** Folded into a drawer (768 to 1199 px): it needs a close button. */
  closable?: boolean
}>()
const emit = defineEmits<{ orderAction: [Order, 'confirm' | 'cancel' | 'resend']; back: []; createOrder: []; team: [string | null]; tagIds: [string[]]; tagsCreated: []; addNote: []; changed: [] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()

const contactId = computed(() => props.conversation.contact?.id ?? null)
const name = computed(() => props.conversation.contact?.name || props.conversation.identity?.name || formatPhone(props.conversation.contact?.phone) || t('contacts.noName'))
const unhappy = useUnhappyReviews()
const isUnhappy = computed(() => !!contactId.value && unhappy.value.includes(contactId.value))

// The profile (value, flags, block): one call. Hidden where the member can't see contacts or the feature is off;
// the panel then shows the counts of the loaded orders, as before.
const profile = ref<ContactProfile | null>(null)
const state = ref<'loading' | 'ready' | 'hidden'>('loading')
async function load() {
  const conversation = props.conversation.id
  if (!conversation || !contactId.value || !can('contacts.contacts.view')) {
    profile.value = null
    state.value = 'hidden'
    return
  }
  if (profile.value?.id !== contactId.value) {
    profile.value = null
    state.value = 'loading'
  }
  const kept = { ...lastProblem }
  try {
    const data = (await call(useApi().GET('/inbox/conversations/{conversation}/customer', { params: { ...inWorkspace(), path: { conversation } } }))).data
    if (props.conversation.id !== conversation) return
    profile.value = data.contact
    state.value = 'ready'
  } catch {
    if (props.conversation.id !== conversation) return
    if (!profile.value) state.value = 'hidden'
    Object.assign(lastProblem, kept)
  }
}
// read again when the customer changes, and when one of their orders does (the counts follow)
watch(() => [props.conversation.id, contactId.value, can('contacts.contacts.view'), (props.orders ?? []).map((o) => `${o.id}:${o.status}`).join()].join('|'), load, { immediate: true })

const stats = computed(() => {
  const v = profile.value?.value
  if (v) return { total: v.counts.orders, delivered: v.counts.delivered, refused: v.counts.refused }
  if (props.ordersHidden || state.value === 'loading' || !props.orders) return null
  return { total: props.orders.length, delivered: props.orders.filter((o) => o.status === 'delivered').length, refused: props.orders.filter((o) => o.status === 'returned').length }
})
const since = computed(() => (profile.value?.first_seen_at ? t('inbox.customerSince', { when: new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'short', year: 'numeric', timeZone: clockZone() }).format(new Date(profile.value.first_seen_at)) }) : ''))
/** What they paid, how often they refuse, and their last order (#74), in one line. */
const worth = computed(() => {
  const v = profile.value?.value
  if (!v) return ''
  return [
    v.values.delivered !== null && v.currency ? `${t('customers.value.lifetime')} ${isolate(formatMoney({ amount: v.values.delivered, currency: v.currency }, locale.value))}` : '',
    v.refusal_rate !== null ? `${t('customers.value.refusal')} ${isolate(formatPercent(v.refusal_rate, locale.value, 0))}` : '',
    v.last_order_at ? t('customers.value.lastOrder', { when: formatDate(v.last_order_at, locale.value, 'short') }) : '',
  ].filter(Boolean).join(' · ')
})
const phone = computed(() => props.conversation.contact?.phone ?? '')
const callable = computed(() => !!phone.value && !isMaskedPhone(phone.value))

// block, flag and merge (W62, W63), from here as from the customer's page
const blocking = ref(false)
const flagging = ref(false)
const merging = ref(false)
const merge = useMergeAccess()
const mayBlock = computed(() => can(BLOCK_PERMISSION))
const mayFlag = computed(() => can(FLAG_PERMISSION))
function changed(next: ContactProfile) {
  profile.value = next
  emit('changed')
}

const OPEN = ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship', 'shipped']
/** The order the panel is about: the open one, else the newest. */
const main = computed(() => props.orders?.find((o) => OPEN.includes(o.status)) ?? props.orders?.[0] ?? null)
const earlier = computed(() => (props.orders ?? []).filter((o) => o.id !== main.value?.id))
const openMain = computed(() => !!main.value && ['new', 'confirming', 'awaiting_deposit'].includes(main.value.status) && !['fix_address', 'review_change'].includes(nextStep(main.value) ?? ''))

const tagging = ref(false)
const tagIds = computed(() => (props.conversation.tags ?? []).map((x) => x.id))
</script>

<template>
  <div class="flex min-h-full flex-col" data-customer-panel>
    <header v-if="page || closable" class="sticky top-0 z-sticky flex shrink-0 items-center gap-2 border-b border-line bg-surface px-2.5 py-2">
      <UiButton v-if="page" icon="arrowStart" variant="ghost" data-view-focus="customer" :label="t('inbox.backToChat')" @click="emit('back')" />
      <div class="min-w-0 flex-1" :class="page ? '' : 'ps-1.5'">
        <component :is="headingTag ?? 'h2'" class="truncate font-semibold">{{ t('inbox.customerInfo') }}</component>
        <p class="truncate text-caption text-muted"><bdi>{{ name }}</bdi> · {{ t(`inbox.channel.${conversation.channel ?? 'whatsapp'}`) }}</p>
      </div>
      <UiButton v-if="!page" icon="x" variant="ghost" size="sm" :label="t('ui.close')" @click="emit('back')" />
    </header>

    <div class="flex flex-1 flex-col gap-2.5 p-3">
      <!-- who they are -->
      <section class="rounded-card border border-line bg-surface p-3" :aria-label="t('inbox.customer')" data-customer-summary>
        <!-- the name shares its line with the buttons; the lines under it have the whole width -->
        <div class="flex items-center gap-2.5">
          <UiAvatar :id="contactId ?? undefined" :name="name" size="lg" />
          <p class="min-w-0 flex-1 truncate font-semibold"><bdi>{{ name }}</bdi></p>
          <NuxtLink v-if="profile" :to="`/contacts/${profile.id}`" class="relative shrink-0 text-caption font-medium text-indigo hit-44 hover:underline">{{ t('inbox.profileLink') }}</NuxtLink>
          <UiMenu v-if="profile && (mayFlag || mayBlock || merge.allowed.value)" class="-me-1.5 shrink-0" :label="t('inbox.customerActions')" placement="end" width="w-56">
            <template #trigger="{ toggle, attrs }"><UiButton icon="more" variant="ghost" size="sm" :label="t('inbox.customerActions')" data-customer-menu v-bind="attrs" @click="toggle" /></template>
            <template #default="{ close }">
              <UiMenuItem v-if="mayFlag" icon="flag" data-flag @click="close(false); flagging = true">{{ t(teamFlag(profile) ? 'customers.flag.remove' : 'customers.flag.action') }}</UiMenuItem>
              <UiMenuItem v-if="merge.allowed.value" icon="users" data-merge @click="close(false); merging = true">{{ t('inbox.findDuplicates') }}</UiMenuItem>
              <template v-if="mayBlock"><UiMenuDivider /><UiMenuItem icon="ban" :tone="isBlocked(profile) ? 'default' : 'danger'" data-quick-block @click="close(false); blocking = true">{{ t(isBlocked(profile) ? 'customers.block.undo' : 'customers.block.action') }}</UiMenuItem></template>
            </template>
          </UiMenu>
        </div>
        <div v-if="since || phone" class="mt-1.5 flex flex-wrap justify-between gap-x-3 text-caption text-muted">
          <p v-if="since" class="whitespace-nowrap">{{ since }}</p>
          <bdi v-if="phone" dir="ltr" class="whitespace-nowrap tabular-nums">{{ formatPhone(phone) }}</bdi>
        </div>
        <UiAlert v-if="profile?.blocked" tone="danger" icon="ban" class="mt-2.5" :title="t('customers.blocked.title')">
          {{ t('customers.blocked.panel') }}
          <span v-if="profile.blocked.reason" class="mt-1 block" dir="auto">{{ t('customers.blocked.reason', { reason: profile.blocked.reason }) }}</span>
        </UiAlert>
        <UiAlert v-if="isUnhappy" tone="danger" class="mt-2.5" :title="t('ops.review.unhappyTitle')">{{ t('ops.review.unhappyBody') }}</UiAlert>
        <div v-if="profile && (profile.value || profile.flags.length)" class="mt-2.5 flex flex-wrap gap-1.5">
          <ContactTierBadge v-if="profile.value" :tier="profile.value.tier" />
          <ContactFlagList v-if="profile.flags.length" :flags="profile.flags" compact />
        </div>
        <UiSkeleton v-if="state === 'loading' && contactId" class="mt-2.5 h-13 w-full" />
        <dl v-else-if="stats" class="mt-2.5 grid grid-cols-3 gap-1.5 text-center">
          <div v-for="s in [{ id: 'orders', n: stats.total }, { id: 'delivered', n: stats.delivered }, { id: 'refused', n: stats.refused }]" :key="s.id" class="flex flex-col-reverse rounded-control py-1.5" :class="s.id === 'refused' && s.n ? 'bg-danger-bg text-danger' : 'bg-surface-page'">
            <dt class="text-caption" :class="s.id === 'refused' && s.n ? '' : 'text-muted'">{{ t(`inbox.stats.${s.id}`) }}</dt><dd class="font-semibold tabular-nums">{{ formatNumber(s.n, locale) }}</dd>
          </div>
        </dl>
        <p v-if="worth" class="mt-2 text-caption text-muted" data-customer-worth>{{ worth }}</p>
        <ConversationSourceChip v-if="conversation.id" :conversation-id="conversation.id" />
        <div v-if="page" class="mt-2.5 flex gap-2">
          <UiButton v-if="profile" class="flex-1" size="lg" variant="secondary" :to="`/contacts/${profile.id}`"><UiIcon name="user" :size="16" />{{ t('customers.panel.profile') }}</UiButton>
          <a v-if="callable" :href="`tel:+${phone.replace(/\D/g, '')}`" class="inline-flex h-11 flex-1 items-center justify-center gap-1.5 rounded-control border border-outline bg-surface font-medium"><UiIcon name="call" :size="16" />{{ t('inbox.call') }}</a>
        </div>
      </section>

      <!-- orders -->
      <p v-if="!contactId" class="px-1 text-caption text-muted">{{ t('inbox.noContact') }}</p>
      <p v-else-if="ordersHidden" class="px-1 text-caption text-muted">{{ t('inbox.ordersHidden') }}</p>
      <UiSkeleton v-else-if="orders === null" class="h-40 w-full" />
      <UiEndPanelSection v-else-if="!main" :title="t('inbox.orders')">
        <p class="text-muted">{{ t('inbox.noOrders') }}</p>
        <UiButton v-if="canCreateOrder" size="sm" variant="secondary" class="mt-2" @click="emit('createOrder')"><UiIcon name="plus" :size="14" />{{ t('ops.chatOrder.action') }}</UiButton>
      </UiEndPanelSection>
      <OrderCard
        v-else
        :key="main.id"
        :order="main"
        :can-confirm="canConfirm"
        :can-update="canUpdate"
        :busy="busyOrder?.id === main.id ? busyOrder.action : null"
        @confirm="emit('orderAction', $event, 'confirm')"
        @cancel="emit('orderAction', $event, 'cancel')"
        @resend="emit('orderAction', $event, 'resend')"
      />
      <UiEndPanelSection v-if="earlier.length" :title="t('inbox.order.older')">
        <template #end><span class="tabular-nums">{{ formatNumber(earlier.length, locale) }}</span></template>
        <div class="-mx-1.5"><OrderCard v-for="o in earlier" :key="o.id" :order="o" :can-confirm="false" compact /></div>
      </UiEndPanelSection>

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

      <UiEndPanelSection v-if="conversation.tags?.length || canReply" :title="t('inbox.tags.label')">
        <template v-if="canReply" #end><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="tagging = true">{{ t(conversation.tags?.length ? 'inbox.tags.change' : 'inbox.tags.add') }}</button></template>
        <p v-if="conversation.tags?.length" class="flex flex-wrap gap-1.5"><InboxTagChip v-for="tag in conversation.tags" :key="tag.id" :tag="tag" /></p>
      </UiEndPanelSection>
      <TagPicker v-if="canReply" v-model="tagging" :tags="tags ?? []" :selected="tagIds" :can-manage="canManageTags" @apply="emit('tagIds', $event); tagging = false" @created="emit('tagsCreated')" />

      <!-- the team's notes: in the chat on a desktop, repeated here where the chat is out of sight -->
      <UiEndPanelSection v-if="page && (notes?.length || canNote)" :title="t('inbox.teamNotes')">
        <template v-if="canNote" #end><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="emit('addNote')">{{ t('inbox.addNote') }}</button></template>
        <ul v-if="notes?.length" class="space-y-2">
          <li v-for="n in notes.slice(0, 5)" :key="n.id" class="rounded-control border border-warning/30 bg-warning-bg px-2.5 py-2">
            <p class="text-caption text-muted"><bdi>{{ nameOf?.(n.author_id) ?? t('inbox.teammate') }}</bdi> · {{ formatDateTime(n.created_at, locale) }}</p>
            <p class="break-words whitespace-pre-wrap" dir="auto"><template v-for="(p, i) in noteParts(n.body, (people ?? []).filter((x) => n.mentions.includes(x.id)))" :key="i"><span v-if="p.mention" class="font-semibold text-indigo">{{ p.text }}</span><template v-else>{{ p.text }}</template></template></p>
          </li>
        </ul>
      </UiEndPanelSection>

      <ContactConsent :contact-id="contactId ?? undefined" class="rounded-card border border-line bg-surface !p-3" />
    </div>

    <!-- a phone: the open order's two actions stay in reach -->
    <footer v-if="page && main && openMain && canConfirm" class="sticky bottom-0 flex shrink-0 gap-2 border-t border-line bg-surface px-3 py-2.5">
      <UiButton v-if="canResendConfirmation(main)" size="lg" variant="secondary" class="flex-1" :loading="busyOrder?.action === 'resend'" :disabled="!!busyOrder" @click="emit('orderAction', main, 'resend')">{{ t('ops.next.resend') }}</UiButton>
      <UiButton size="lg" class="flex-1" :loading="busyOrder?.action === 'confirm'" :disabled="!!busyOrder" @click="emit('orderAction', main, 'confirm')"><UiIcon name="check" :size="16" />{{ t('order.confirm') }}</UiButton>
    </footer>

    <CustomerBlockDialog v-model="blocking" :contact="profile" @done="changed" />
    <CustomerFlagDialog v-model="flagging" :contact="profile" @done="changed" />
    <CustomerMergeDialog v-if="profile && merge.allowed.value" v-model="merging" :contact="profile" @merged="load(); emit('changed')" />
  </div>
</template>
