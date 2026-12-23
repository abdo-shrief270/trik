<script setup lang="ts">
import type { SideItem } from '../../ui/components/UiSideGroup.vue'
import { useInboxCounts } from '../composables/useInboxCounts'
import { useInboxPeople } from '../composables/useInboxPeople'
import { useInboxSearch } from '../composables/useInboxSearch'
import { useInboxTags, useMentionCount, useSavedViews } from '../composables/useInboxTools'
import { ORDER_GROUPS, ORDER_GROUP_ICON } from '../utils/orders'
import { INBOX_QUEUES, clearedView, sameFilters, savableFilters, stateFromFilters, tagDot, viewFilters, viewFromQuery, viewQuery, type InboxChannel, type InboxViewState } from '../utils/tools'

/**
 * The inbox's side panel (UiFrame's `#side`): queues, the order groups, channels, the team, teams, tags and saved
 * views. Every item is a link to `/inbox?…`, so it works the same from the comments page; the inbox page reads the view
 * back from the URL.
 *
 * What the API counts (GET /inbox/counts) has its number, and is a view of its own from the open queue, so the list
 * shows as many rows as the number says. Teams and tags have no number: they narrow the view that is open.
 */
const props = defineProps<{ page?: 'comments' }>()
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, optIn } = useFeatures()

const onInbox = computed(() => route.path === '/inbox' && !props.page)
const state = computed<InboxViewState>(() => (onInbox.value ? viewFromQuery(route.query) : { queue: 'open', tag: null, priority: [], unread: false }))
// another queue is another list; narrowing the same one keeps the open chat open
const to = (patch: Partial<InboxViewState>) => ({ path: '/inbox', query: { ...viewQuery({ ...state.value, ...patch }), ...(onInbox.value && !patch.queue && typeof route.query.c === 'string' ? { c: route.query.c } : {}) } })

/** A counted view: every open conversation of one kind. Pressed again, back to all the open ones. */
const view = (active: boolean, patch: Partial<InboxViewState>) => {
  const next: InboxViewState = { ...clearedView(state.value), queue: 'open', ...(active ? {} : patch) }
  return { path: '/inbox', query: { ...viewQuery(next), ...(onInbox.value && state.value.queue === 'open' && typeof route.query.c === 'string' ? { c: route.query.c } : {}) } }
}
const { counts } = useInboxCounts()
/** The number beside a counted item: 0 when the answer leaves it out, none before the first answer. */
const nOf = <T extends { count: number }>(list: T[] | undefined, is: (x: T) => boolean) => (list ? list.find(is)?.count ?? 0 : null)

const { count: mentionCount, refresh: refreshMentions } = useMentionCount()
onMounted(refreshMentions)
const queues = computed<SideItem[]>(() => INBOX_QUEUES.map((q) => ({
  key: q,
  label: t(`inbox.filters.${q}`),
  to: to({ queue: q, ...(q === 'mine' || q === 'unassigned' ? { assignee: null } : {}) }),
  active: onInbox.value && state.value.queue === q && !(state.value.assignee && q === 'open'),
  count: q === 'closed' ? null : counts.value?.queues[q] ?? (q === 'mine' ? session.workspace?.badges?.assigned_to_me ?? null : q === 'mentions' ? mentionCount.value || null : null),
})))

// Orders: what the customers' open orders wait for. High risk only where the refusal risk is on.
const orders = computed<SideItem[]>(() => (can('orders.orders.view') && enabled('orders') ? ORDER_GROUPS.filter((g) => g !== 'high_risk' || enabled('risk')) : []).map((g) => {
  const active = onInbox.value && state.value.order === g
  return { key: g, label: t(`inbox.byOrder.${g}`), icon: ORDER_GROUP_ICON[g], to: view(active, { order: g }), active, count: counts.value?.orders?.[g] ?? null, tone: g === 'high_risk' && counts.value?.orders?.[g] ? 'danger' as const : undefined }
}))

// Channels: every WhatsApp number when there is more than one, then the other channels that are turned on here.
const { active: numbers } = useWhatsAppNumbers()
const others = computed<InboxChannel[]>(() => (['instagram', 'messenger', 'webchat'] as const).filter((c) => optIn(c)))
const showComments = computed(() => can('channels.comments.view') && (optIn('instagram') || optIn('messenger')))
const numberName = (n: { label?: string | null; display_phone_number?: string | null; external_id?: string }) => n.label?.trim() || n.display_phone_number || n.external_id || t('inbox.number.one')
const channels = computed<SideItem[]>(() => {
  const s = state.value
  const one = (c: InboxChannel) => s.channel?.length === 1 && s.channel[0] === c
  const list: SideItem[] = []
  if (numbers.value.length > 1) {
    for (const n of numbers.value) list.push({ key: `num:${n.id}`, label: t('inbox.side.whatsappNumber', { name: numberName(n) }), to: view(onInbox.value && s.number === n.id, { number: n.id ?? null }), active: onInbox.value && s.number === n.id, count: nOf(counts.value?.numbers, (x) => x.number_id === n.id) })
  } else if (others.value.length) {
    list.push({ key: 'ch:whatsapp', label: t('inbox.channel.whatsapp'), to: view(onInbox.value && one('whatsapp'), { channel: ['whatsapp'] }), active: onInbox.value && one('whatsapp'), count: counts.value?.channels.whatsapp ?? null })
  }
  for (const c of others.value) list.push({ key: `ch:${c}`, label: t(`inbox.channel.${c}`), to: view(onInbox.value && one(c), { channel: [c] }), active: onInbox.value && one(c), count: counts.value?.channels[c] ?? null })
  if (showComments.value) list.push({ key: 'comments', label: t('inbox.side.comments'), icon: 'note', to: '/inbox/comments', active: props.page === 'comments', count: counts.value?.comments ?? null })
  return list
})
const channelOf = (key: string): InboxChannel => (key.startsWith('ch:') ? (key.slice(3) as InboxChannel) : 'whatsapp')

// The team: one person's conversations. "You" is the Assigned to me queue.
const { members } = useInboxPeople()
const team = computed<SideItem[]>(() => members.value.filter((m) => m.user_id && m.name).map((m) => {
  const me = m.user_id === session.user?.id
  const active = onInbox.value && (me ? state.value.queue === 'mine' : state.value.assignee === m.user_id && state.value.queue !== 'mine' && state.value.queue !== 'unassigned')
  return {
    key: m.user_id as string,
    label: me ? t('inbox.side.you', { name: m.name }) : (m.name as string),
    to: view(active, me ? { queue: 'mine' } : { assignee: m.user_id }),
    active,
    count: nOf(counts.value?.teammates, (x) => x.user_id === m.user_id),
  }
}))
const memberName = (id: string) => members.value.find((m) => m.user_id === id)?.name ?? '?'

const { teams } = useTeams()
const teamItems = computed<SideItem[]>(() => (teams.value.length ? [...teams.value.map((x) => ({ key: x.id, label: x.name })), { key: 'none', label: t('inbox.team.none') }] : []).map((x) => ({
  ...x, icon: 'building' as const, to: to({ team: state.value.team === x.key ? null : x.key }), active: onInbox.value && state.value.team === x.key,
})))

const { tags } = useInboxTags()
const tagItems = computed<SideItem[]>(() => tags.value.map((x) => ({ key: x.id, label: x.name, to: to({ tag: state.value.tag === x.id ? null : x.id }), active: onInbox.value && state.value.tag === x.id })))
const tagColor = (id: string) => tagDot(tags.value.find((x) => x.id === id)?.color)

// Saved views: a link each (its search is found by the view's id, ?v=); the one the list shows now is marked.
const saved = useSavedViews()
const asked = useInboxSearch()
const current = computed(() => savableFilters(viewFilters(state.value, asked.value)))
const views = computed<SideItem[]>(() => saved.views.value.map((v) => {
  const { state: s } = stateFromFilters(v.filters)
  return { key: v.id, label: v.name, icon: 'filter' as const, to: { path: '/inbox', query: { ...viewQuery({ ...clearedView(s), ...s }), v: v.id } }, active: onInbox.value && sameFilters(v.filters ?? {}, current.value) }
}))
</script>

<template>
  <nav v-if="enabled('inbox')" :aria-label="t('inbox.side.label')" data-inbox-side>
    <UiSideGroup :title="t('inbox.side.inbox')" :items="queues" collapsible />
    <UiSideGroup v-if="orders.length" :title="t('inbox.side.orders')" :items="orders" collapsible data-inbox-orders />
    <UiSideGroup v-if="channels.length" :title="t('inbox.side.channels')" :items="channels" collapsible>
      <template #item="{ item }">
        <UiIcon v-if="item.icon" :name="item.icon" :size="15" class="shrink-0" />
        <ChannelIcon v-else :channel="channelOf(item.key)" :size="15" />
      </template>
    </UiSideGroup>
    <UiSideGroup v-if="team.length > 1" :title="t('inbox.side.team')" :items="team" collapsible>
      <template #item="{ item }"><UiAvatar :id="item.key" :name="memberName(item.key)" size="xs" /></template>
    </UiSideGroup>
    <UiSideGroup v-if="teamItems.length" :title="t('inbox.side.teams')" :items="teamItems" collapsible />
    <UiSideGroup v-if="tagItems.length" :title="t('inbox.side.tags')" :items="tagItems" collapsible>
      <template #item="{ item }"><span class="mx-1 size-2 shrink-0 rounded-pill" :class="tagColor(item.key)" aria-hidden="true" /></template>
    </UiSideGroup>
    <UiSideGroup v-if="views.length" :title="t('inbox.side.views')" :items="views" collapsible />
  </nav>
</template>
