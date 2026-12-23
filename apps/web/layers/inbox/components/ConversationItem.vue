<script setup lang="ts">
import type { Conversation } from '../composables/useInbox'
import { PRIORITY_STYLE, dueState, highlightParts, snippetParts, untilLabel, waitParts, type Priority } from '../utils/tools'

/**
 * One conversation in the list (W1): who, the channel, when, the last message, then one line of chips. Every row has
 * the same height (the chips never wrap), which is what lets a long list draw only the rows on screen.
 */
const props = defineProps<{
  conversation: Conversation
  active: boolean
  assigneeName?: string | null
  /** The team (queue) it belongs to, when this person can see teams (#84). */
  teamName?: string | null
  /** The WhatsApp number it is on, when the workspace has more than one (#267): a coloured marker with its name. */
  number?: { label?: string | null; display_phone_number?: string | null; external_id?: string; color?: string | null; test?: boolean } | null
  /** The search that found this row: its match is marked in the name and the last message. */
  highlight?: string | null
  /** Rows show a tick box (bulk actions). */
  selecting?: boolean
  selected?: boolean
  timeZone?: string
  /** The inbox's view in the URL, so opening a row keeps it. */
  query: Record<string, unknown>
}>()
const emit = defineEmits<{ toggle: [shift: boolean] }>()
const { t, locale } = useI18n()

const numberLabel = computed(() => (props.number ? props.number.label?.trim() || props.number.display_phone_number || props.number.external_id || '' : ''))
const numberTint = computed(() => (/^#[0-9a-fA-F]{6}$/.test(props.number?.color ?? '') ? (props.number?.color as string) : null))
const name = computed(() => props.conversation.contact?.name || props.conversation.identity?.name || formatPhone(props.conversation.contact?.phone))
const unhappy = useUnhappyReviews()
const isUnhappy = computed(() => !!props.conversation.contact?.id && unhappy.value.includes(props.conversation.contact.id))
const unread = computed(() => props.conversation.unread_count ?? 0)
const preview = computed(() => {
  const last = props.conversation.last_message
  if (!last) return ''
  const text = last.preview || t(`inbox.kind.${['image', 'video', 'audio', 'document', 'sticker', 'location', 'template'].includes(last.type ?? '') ? last.type : 'unsupported'}`)
  // a welcome or away message Trik sent on its own (#132) is not "You"
  return last.direction === 'out' ? `${t(last.automatic ? 'inbox.automatic' : 'inbox.you')}: ${text}` : text
})
// A search that matched a message (#548): the words around the match, as plain text, instead of the last message.
const snippet = computed(() => (props.highlight && props.conversation.match?.in === 'message' ? snippetParts(props.conversation.match.snippet) : []))
// The response target (#231): past it, or 15 minutes or less away. Open conversations only.
const now = useMinuteClock()
const due = computed(() => {
  if (props.conversation.status === 'closed') return null
  const d = dueState(props.conversation.response, now.value)
  if (!d) return null
  const w = waitParts(d.minutes)
  return { state: d.state, label: t(`inbox.due.${d.state}`, { time: t(`inbox.due.${w.unit}`, { n: formatNumber(w.n, locale.value) }) }) }
})
const when = computed(() => shortTime(props.conversation.last_message?.at, locale.value))
const priority = computed(() => ((props.conversation.priority ?? 'none') as Priority))
const tags = computed(() => props.conversation.tags ?? [])
const snoozed = computed(() => (props.conversation.snoozed_until && Date.parse(props.conversation.snoozed_until) > Date.now() ? untilLabel(props.conversation.snoozed_until, locale.value, props.timeZone ?? 'Africa/Cairo') : ''))
// A search by phone number: the number is what matched, so show it beside a named customer too.
const phoneHit = computed(() => !!props.highlight && !!props.conversation.contact?.name && /^[+\d\s()-]+$/.test(props.highlight) && !isMaskedPhone(props.conversation.contact?.phone))
const channel = computed(() => props.conversation.channel ?? 'whatsapp')
const flagged = computed(() => (props.conversation.contact?.flags?.length ?? 0) > 0)
</script>

<template>
  <div
    class="relative flex h-[5.75rem] border-b border-line-soft transition-colors duration-fast"
    :class="active ? 'bg-surface-selected' : selected ? 'bg-surface-selected' : 'hover:bg-surface-hover'"
    data-conversation-row
  >
    <span v-if="active" class="absolute inset-y-0 start-0 w-[3px] bg-indigo" aria-hidden="true" />
    <label v-if="selecting" class="relative flex w-9 shrink-0 cursor-pointer items-center justify-center ps-2.5 hit-44">
      <input type="checkbox" class="size-4 accent-indigo" :checked="selected" :aria-label="t('ui.table.selectRow', { label: name })" data-select @click="emit('toggle', $event.shiftKey)">
    </label>
    <NuxtLink
      :to="{ query: { ...query, c: conversation.id, p: undefined, mentions: undefined } }"
      class="flex min-w-0 flex-1 gap-3 py-3 pe-3.5 outline-none focus-visible:shadow-focus"
      :class="selecting ? 'ps-1.5' : 'ps-3.5'"
      :aria-current="active ? 'true' : undefined"
      :data-conversation="conversation.id"
    >
      <UiAvatar :id="conversation.contact?.id" :name="name" />
      <span class="min-w-0 flex-1">
        <span class="flex items-center justify-between gap-2">
          <span class="flex min-w-0 items-center gap-1.5">
            <span v-if="unread" class="size-2 shrink-0 rounded-pill bg-indigo" aria-hidden="true" />
            <UiIcon v-if="priority === 'urgent' || priority === 'high'" :name="PRIORITY_STYLE[priority].icon" :size="14" class="shrink-0" :class="PRIORITY_STYLE[priority].text" :label="t(`inbox.priority.${priority}`)" />
            <span class="truncate" :class="unread ? 'font-bold' : 'font-semibold'" :dir="conversation.contact?.name ? 'auto' : 'ltr'"><template v-for="(p, i) in highlightParts(name, highlight)" :key="i"><mark v-if="p.hit" class="rounded-sm bg-warning-bg text-inherit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
            <ChannelIcon :channel="channel" :label="t(`inbox.channel.${channel}`)" />
            <span v-if="phoneHit" class="shrink-0 text-caption text-muted" dir="ltr">{{ formatPhone(conversation.contact?.phone) }}</span>
          </span>
          <time class="shrink-0 text-caption text-muted tabular-nums" :datetime="conversation.last_message?.at">{{ when }}</time>
        </span>
        <span class="mt-px flex items-center justify-between gap-2">
          <span v-if="snippet.length" class="truncate text-caption text-muted" dir="auto" data-search-snippet><UiIcon name="search" :size="12" class="me-1 inline-block align-[-1px]" :label="t('inbox.search.inMessage')" /><template v-for="(p, i) in snippet" :key="i"><mark v-if="p.hit" class="rounded-sm bg-warning-bg font-semibold text-ink">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
          <span v-else class="truncate text-caption" :class="unread ? 'text-ink' : 'text-muted'" dir="auto"><template v-for="(p, i) in highlightParts(preview, highlight)" :key="i"><mark v-if="p.hit" class="rounded-sm bg-warning-bg text-inherit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
          <UiBadge v-if="unread" tone="indigo" :count="unread" />
        </span>
        <!-- one line of chips, never wrapping: what does not fit is cut, the row keeps its height -->
        <span class="mt-1.5 flex h-5 items-center gap-1 overflow-hidden">
          <UiChip v-if="conversation.contact?.blocked" tone="bad" icon="ban">{{ t('inbox.row.blocked') }}</UiChip>
          <UiChip v-if="isUnhappy" tone="bad" icon="alert">{{ t('ops.review.unhappyBadge') }}</UiChip>
          <UiChip v-if="due" :tone="due.state === 'overdue' ? 'bad' : 'warn'" :icon="due.state === 'overdue' ? 'alert' : 'clock'" :data-due="due.state">{{ due.label }}</UiChip>
          <UiChip v-if="flagged && !conversation.contact?.blocked" tone="warn" icon="flag">{{ t('inbox.row.flagged') }}</UiChip>
          <UiChip v-if="conversation.status === 'closed'" tone="mute">{{ t('inbox.closed') }}</UiChip>
          <UiChip v-if="snoozed" tone="mute" icon="clock">{{ t('inbox.snooze.until') }} <span dir="ltr">{{ snoozed }}</span></UiChip>
          <UiChip v-if="conversation.window && !conversation.window.open && conversation.status !== 'closed'" tone="warn" icon="clock">{{ t('inbox.windowClosedShort') }}</UiChip>
          <UiChip v-if="assigneeName" tone="mute" icon="user">{{ assigneeName }}</UiChip>
          <UiChip v-if="teamName" tone="mute" icon="building"><span class="max-w-24 truncate" dir="auto">{{ teamName }}</span></UiChip>
          <UiChip v-if="number && numberLabel" tone="out" :title="t('inbox.number.on', { name: numberLabel })" data-number-marker>
            <span class="size-2 shrink-0 rounded-pill" :class="numberTint ? '' : 'bg-muted'" :style="numberTint ? { backgroundColor: numberTint } : undefined" aria-hidden="true" /><span class="sr-only">{{ t('inbox.number.label') }}:</span><span class="max-w-24 truncate" :dir="number.label ? 'auto' : 'ltr'">{{ numberLabel }}</span><span v-if="number.test">· {{ t('whatsapp.list.test') }}</span>
          </UiChip>
          <InboxTagChip v-for="tag in tags.slice(0, 2)" :key="tag.id" :tag="tag" class="!max-w-28 shrink-0" />
          <span v-if="tags.length > 2" class="shrink-0 text-caption text-muted" dir="ltr">+{{ tags.length - 2 }}</span>
        </span>
        <span class="sr-only">{{ unread ? t('shell.unreadCount', { n: unread }) : '' }}</span>
      </span>
    </NuxtLink>
  </div>
</template>
