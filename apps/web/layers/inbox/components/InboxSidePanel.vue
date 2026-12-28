<script setup lang="ts">
import type { SideItem } from '../../ui/components/UiSideGroup.vue'
import { useInboxFilters } from '../composables/useInboxFilters'
import { useInboxPeople } from '../composables/useInboxPeople'
import { useMentionCount } from '../composables/useInboxTools'
import { INBOX_CHANNELS, INBOX_QUEUES } from '../utils/tools'

/**
 * The inbox's side panel (UiFrame's `#side`): the queue, one of a list; under it the saved views; then the filters,
 * which add up with each other and with the queue. Queues and views are links to `/inbox?…`, so they work the same
 * from the comments page (which has no filters of its own); the inbox page reads the view back from the address.
 */
const props = defineProps<{ page?: 'comments' }>()
defineEmits<{ saveView: [] }>()
const { t } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, optIn } = useFeatures()
const { state, press, clear, fields, chosen, applied, counts, activeView, inView, viewAddress, queueAddress } = useInboxFilters()

const { count: mentionCount, refresh: refreshMentions } = useMentionCount()
onMounted(refreshMentions)
const showComments = computed(() => can('channels.comments.view') && (optIn('instagram') || optIn('messenger')))
const shown = (n: number | null) => (n === null ? null : capped(n))
const queues = computed<SideItem[]>(() => [
  ...INBOX_QUEUES.map((q) => ({
    key: q,
    label: t(`inbox.filters.${q}`),
    to: queueAddress(q),
    active: !props.page && !inView.value && state.value.queue === q,
    count: q === 'closed' ? null : shown(counts.value?.queues[q] ?? (q === 'mine' ? session.workspace?.badges?.assigned_to_me ?? null : q === 'mentions' ? mentionCount.value || null : null)),
  })),
  ...(showComments.value ? [{ key: 'comments', label: t('inbox.side.comments'), icon: 'note' as const, to: '/inbox/comments', active: props.page === 'comments', count: shown(counts.value?.comments ?? null) }] : []),
])

/** A number on its own is WhatsApp's. */
const iconOf = (value: string) => INBOX_CHANNELS.find((c) => c === value) ?? 'whatsapp'
const { members } = useInboxPeople()
const memberName = (id: string) => members.value.find((m) => m.user_id === id)?.name ?? '?'
</script>

<template>
  <nav v-if="enabled('inbox')" :aria-label="t('inbox.side.label')" data-inbox-side>
    <UiSideGroup :title="t('inbox.queue')" :items="queues" collapsible />
    <!-- a link each (its search is found by the view's id, ?v=); the one the list shows now is the current row, not its queue -->
    <SavedViews list="inbox" :active="inView ? activeView?.id ?? null : null" :to="viewAddress" :manage="!page" data-inbox-views @manage="$emit('saveView')" />
    <UiFilterSide v-if="!page" :fields="fields" :chosen="chosen" :on="applied.length" @press="press" @clear="clear">
      <template #option="{ field, option }">
        <ChannelIcon v-if="field.id === 'channel' && !option.sub" :channel="iconOf(option.value)" :size="15" />
        <UiAvatar v-else-if="field.id === 'assignee'" :id="option.value" :name="memberName(option.value)" size="xs" />
      </template>
    </UiFilterSide>
  </nav>
</template>
