<script setup lang="ts">
import type { components } from '~/types/api'
import type { InboxTag } from '../../inbox/composables/useInboxTools'
import { refusalTone, shownPhone, type ContactProfile } from '../utils/customers'

/**
 * The end panel of the customers list (W10): who they are, their numbers, tags, consent, latest orders and flags,
 * and the ways on (the chat, the profile, flag, block). It reads the full profile when a row is picked.
 */
const props = defineProps<{ row: components['schemas']['ContactListItem'] }>()
const emit = defineEmits<{ close: []; changed: [ContactProfile]; tagged: [string, string[]] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const when = useWhen()
const session = useSessionStore()
// a suspended workspace changes nothing (423)
const mayEdit = computed(() => can('contacts.contacts.update') && !session.suspended)
const mayBlock = computed(() => can('contacts.contacts.block') && !session.suspended)
const id = computed(() => props.row.id)
const { profile, loading, error, load } = useCustomerProfile(() => id.value, () => can('contacts.contacts.view'))
const { orders, failed, allowed: mayOrders } = useCustomerOrders(() => id.value, 3)
const { conversation, mayTag, saving, setTags } = useCustomerConversation(() => (can('inbox.conversations.view') ? props.row.conversation_id : null))
const { tags, reload: reloadTags } = useInboxTags()
const waiting = useDelayedLoading(() => loading.value)

const name = computed(() => props.row.name || t('contacts.noName'))
const num = (n: number) => formatNumber(n, locale.value)
const date = (iso: string | null | undefined) => when(iso) || '—'
const mine = computed<InboxTag[]>(() => (conversation.value?.tags as InboxTag[] | undefined) ?? tags.value.filter((x) => props.row.tag_ids?.includes(x.id)))
const picking = ref(false)
async function apply(ids: string[]) {
  picking.value = false
  if (await setTags(ids)) emit('tagged', props.row.id, ids)
}
const blocking = ref(false)
const flagging = ref(false)
function changed(next: ContactProfile) {
  if (next.id !== props.row.id) return
  profile.value = next
  emit('changed', next)
}
const marketing = computed(() => profile.value?.consent?.states.find((s) => s.purpose === 'marketing') ?? null)
const CONSENT = { granted: 'ok', revoked: 'bad', none: 'mute' } as const
const stats = computed(() => {
  const v = profile.value?.value
  return v ? [
    { id: 'orders', n: v.counts.orders, tone: '' },
    { id: 'delivered', n: v.counts.delivered, tone: '' },
    { id: 'refusal', n: v.counts.refused, tone: refusalTone(v.refusal_rate) === 'danger' ? 'bg-danger-bg text-danger' : refusalTone(v.refusal_rate) === 'warning' ? 'bg-warning-bg text-warning' : '' },
  ] : []
})
</script>

<template>
  <UiEndPanel :title="name" @close="emit('close')">
    <template #avatar><UiAvatar :id="row.id" :name="name" size="md" /></template>
    <template #subtitle><bdi dir="ltr" class="tabular-nums">{{ shownPhone(row.phone, formatPhone) }}</bdi></template>

    <dl v-if="stats.length" class="grid grid-cols-3 gap-2">
      <div v-for="s in stats" :key="s.id" class="flex flex-col-reverse rounded-control px-2 py-1.5 text-center" :class="s.tone || 'bg-surface-sunken'">
        <dt class="text-caption" :class="s.tone ? '' : 'text-muted'">{{ t(`customers.value.${s.id}`) }}</dt>
        <dd class="font-semibold tabular-nums">{{ num(s.n) }}</dd>
      </div>
    </dl>
    <div class="flex gap-2">
      <UiButton v-if="row.conversation_id && can('inbox.conversations.view')" size="sm" class="flex-1" :to="`/inbox?c=${row.conversation_id}`"><UiIcon name="chat" :size="14" />{{ t('customers.openChat') }}</UiButton>
      <UiButton size="sm" variant="secondary" :class="row.conversation_id ? '' : 'flex-1'" :to="`/contacts/${row.id}`" data-open-profile>{{ t('customers.panel.short') }}</UiButton>
      <UiMenu v-if="profile && (mayEdit || mayBlock)" :label="t('customers.more')" placement="end">
        <template #trigger="{ toggle, attrs }"><UiButton icon="more" size="sm" variant="secondary" :label="t('customers.more')" v-bind="attrs" @click="toggle" /></template>
        <template #default="{ close }">
          <UiMenuItem v-if="mayEdit" icon="flag" @click="close(); flagging = true">{{ t(profile.flags.some((f) => f.code === 'manual') ? 'customers.flag.remove' : 'customers.flag.action') }}</UiMenuItem>
          <UiMenuItem v-if="mayBlock" icon="ban" :tone="profile.blocked ? 'default' : 'danger'" @click="close(); blocking = true">{{ t(profile.blocked ? 'customers.block.undo' : 'customers.block.action') }}</UiMenuItem>
        </template>
      </UiMenu>
    </div>

    <UiErrorState v-if="error" compact :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" @retry="load" />
    <UiSkeletonRows v-else-if="!profile" v-show="waiting" shape="lines" :rows="6" />
    <template v-else>
      <UiAlert v-if="profile.blocked" tone="danger" icon="ban" :title="t('customers.blocked.title')">
        {{ t('customers.blocked.panel') }}
        <span v-if="profile.blocked.reason" class="mt-1 block"><bdi>{{ t('customers.blocked.reason', { reason: profile.blocked.reason }) }}</bdi></span>
      </UiAlert>

      <UiEndPanelSection v-if="row.conversation_id && (mine.length || mayTag)" :title="t('inbox.tags.label')">
        <template v-if="mayTag" #end><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" :disabled="saving" @click="picking = true">{{ t(mine.length ? 'customers.tags.change' : 'inbox.tags.add') }}</button></template>
        <p v-if="mine.length" class="flex flex-wrap gap-1.5"><InboxTagChip v-for="tag in mine" :key="tag.id" :tag="tag" /></p>
        <p v-else class="text-caption text-muted">{{ t('customers.tags.none') }}</p>
      </UiEndPanelSection>

      <UiEndPanelSection :title="t('customers.profile.details')">
        <dl class="space-y-2">
          <div v-if="profile.value" class="flex justify-between gap-3"><dt class="text-muted">{{ t('customers.col.tier') }}</dt><dd>{{ t(`customers.tier.${profile.value.tier}`) }}</dd></div>
          <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.firstSeen') }}</dt><dd>{{ date(profile.first_seen_at) }}</dd></div>
          <div v-if="profile.last_seen_at" class="flex justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.lastSeen') }}</dt><dd>{{ relativeTime(profile.last_seen_at, locale) }}</dd></div>
          <div v-if="profile.value?.currency" class="flex justify-between gap-3"><dt class="text-muted">{{ t('customers.value.lifetime') }}</dt><dd><bdi>{{ formatMoney({ amount: profile.value.values.delivered, currency: profile.value.currency }, locale) }}</bdi></dd></div>
          <div v-if="profile.email" class="flex justify-between gap-3"><dt class="text-muted">{{ t('customers.col.email') }}</dt><dd class="min-w-0"><bdi dir="ltr" class="break-all">{{ profile.email }}</bdi></dd></div>
          <div v-if="profile.language" class="flex justify-between gap-3"><dt class="text-muted">{{ t('customers.profile.language') }}</dt><dd>{{ t(`customers.profile.languages.${profile.language}`) }}</dd></div>
        </dl>
      </UiEndPanelSection>

      <UiEndPanelSection v-if="profile.consent" :title="t('consent.title')">
        <dl class="space-y-2">
          <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('consent.purpose.marketing') }}</dt><dd><UiChip :tone="CONSENT[marketing?.status ?? 'none']">{{ t(`consent.status.${marketing?.status ?? 'none'}`) }}</UiChip></dd></div>
          <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('consent.purpose.utility') }}</dt><dd><UiChip :tone="profile.consent.may_receive.utility ? 'ok' : 'bad'">{{ t(profile.consent.may_receive.utility ? 'consent.may.yes' : 'consent.may.no') }}</UiChip></dd></div>
        </dl>
        <p v-if="marketing?.changed_at" class="mt-2 text-caption text-muted">{{ marketing.source ? `${t(`consent.source.${marketing.source}`)} · ` : '' }}<bdi>{{ date(marketing.changed_at) }}</bdi></p>
      </UiEndPanelSection>

      <UiEndPanelSection v-if="mayOrders" :title="t('customers.orders.title')">
        <p v-if="failed" class="text-caption text-muted">{{ t('customers.orders.failed') }}</p>
        <UiSkeleton v-else-if="!orders" class="h-16 w-full" />
        <p v-else-if="!orders.length" class="text-caption text-muted">{{ t('customers.orders.none') }}</p>
        <ul v-else class="divide-y divide-line-soft">
          <li v-for="o in orders" :key="o.id">
            <NuxtLink :to="`/orders/${o.id}`" class="flex min-h-9 flex-wrap items-center gap-x-2 gap-y-0.5 py-1.5 hover:bg-surface-hover">
              <bdi dir="ltr" class="font-semibold text-indigo">#{{ orderNo(o.number) }}</bdi>
              <OrderStateChip :status="o.status" />
              <bdi class="ms-auto whitespace-nowrap tabular-nums">{{ formatMoney(o.total, locale) }}</bdi>
              <span class="ms-auto text-caption whitespace-nowrap text-muted">{{ date(o.placed_at) }}</span>
            </NuxtLink>
          </li>
        </ul>
      </UiEndPanelSection>

      <UiEndPanelSection v-if="profile.flags.length" :title="t('customers.flags.title')"><ContactFlagList :flags="profile.flags" /></UiEndPanelSection>
    </template>

    <TagPicker v-if="mayTag" v-model="picking" :tags="tags" :selected="mine.map((x) => x.id)" :can-manage="can('inbox.tags.manage')" :busy="saving" @apply="apply" @created="reloadTags" />
    <CustomerBlockDialog v-model="blocking" :contact="profile" @done="changed" />
    <CustomerFlagDialog v-model="flagging" :contact="profile" @done="changed" />
  </UiEndPanel>
</template>
