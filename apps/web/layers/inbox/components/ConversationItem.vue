<script setup lang="ts">
import type { Conversation } from '../composables/useInbox'
import { PRIORITY_STYLE, dueState, highlightParts, snippetParts, untilLabel, waitParts, type Priority } from '../utils/tools'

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
}>()
const emit = defineEmits<{ toggle: [shift: boolean] }>()
const { t, locale } = useI18n()

const numberLabel = computed(() => (props.number ? props.number.label?.trim() || props.number.display_phone_number || props.number.external_id || '' : ''))
const numberTint = computed(() => (/^#[0-9a-fA-F]{6}$/.test(props.number?.color ?? '') ? (props.number?.color as string) : '#5B6170'))
const name = computed(() => props.conversation.contact?.name || formatPhone(props.conversation.contact?.phone))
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
// A search by phone number: the number is what matched, so show it under a named customer too.
const phoneHit = computed(() => !!props.highlight && !!props.conversation.contact?.name && /^[+\d\s()-]+$/.test(props.highlight) && !isMaskedPhone(props.conversation.contact?.phone))
</script>

<template>
  <div class="relative flex border-b border-line transition-colors duration-fast" :class="active ? 'bg-indigo-soft/70' : selected ? 'bg-indigo-soft/40' : 'hover:bg-paper'">
    <span v-if="active" class="absolute inset-y-0 start-0 w-1 bg-indigo" aria-hidden="true" />
    <label v-if="selecting" class="flex w-11 shrink-0 cursor-pointer items-center justify-center ps-2">
      <input type="checkbox" class="size-4 accent-indigo" :checked="selected" :aria-label="t('ui.table.selectRow', { label: name })" data-select @click="emit('toggle', $event.shiftKey)">
    </label>
    <NuxtLink
      :to="{ query: { ...$route.query, c: conversation.id, p: undefined, mentions: undefined } }"
      class="flex min-w-0 flex-1 gap-3 py-3.5 pe-4"
      :class="selecting ? 'ps-1' : 'ps-4'"
      :aria-current="active ? 'true' : undefined"
      :data-conversation="conversation.id"
    >
      <UiAvatar :id="conversation.contact?.id" :name="name" />
      <span class="min-w-0 flex-1">
        <span class="flex items-baseline justify-between gap-2">
          <span class="flex min-w-0 items-center gap-1.5">
            <span v-if="unread" class="size-2 shrink-0 rounded-chip bg-indigo" aria-hidden="true" />
            <UiIcon v-if="priority === 'urgent' || priority === 'high'" :name="PRIORITY_STYLE[priority].icon" :size="14" class="shrink-0" :class="PRIORITY_STYLE[priority].text" :label="t(`inbox.priority.${priority}`)" />
            <span class="truncate" :class="unread ? 'font-bold' : 'font-semibold'" :dir="conversation.contact?.name ? 'auto' : 'ltr'"><template v-for="(p, i) in highlightParts(name, highlight)" :key="i"><mark v-if="p.hit" class="rounded-sm bg-warning-bg text-inherit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
          </span>
          <time class="shrink-0 text-xs text-muted" :datetime="conversation.last_message?.at">{{ when }}</time>
        </span>
        <span v-if="phoneHit" class="block truncate text-xs text-muted" dir="ltr">{{ formatPhone(conversation.contact?.phone) }}</span>
        <span class="mt-0.5 flex items-center justify-between gap-2">
          <span v-if="snippet.length" class="truncate text-sm text-muted" dir="auto" data-search-snippet><UiIcon name="search" :size="12" class="me-1 inline-block align-[-1px]" :label="t('inbox.search.inMessage')" /><template v-for="(p, i) in snippet" :key="i"><mark v-if="p.hit" class="rounded-sm bg-warning-bg font-semibold text-ink">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
          <span v-else class="truncate text-sm" :class="unread ? 'text-ink' : 'text-muted'" dir="auto"><template v-for="(p, i) in highlightParts(preview, highlight)" :key="i"><mark v-if="p.hit" class="rounded-sm bg-warning-bg text-inherit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
          <UiBadge v-if="unread" tone="indigo" :count="unread" />
        </span>
        <span class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
          <span v-if="isUnhappy" class="inline-flex items-center gap-1 rounded-md bg-danger-bg px-1.5 py-0.5 font-semibold text-danger"><UiIcon name="alert" :size="12" />{{ t('ops.review.unhappyBadge') }}</span>
          <span v-if="due" class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 font-semibold" :class="due.state === 'overdue' ? 'bg-danger-bg text-danger' : 'bg-warning-bg text-warning'" :data-due="due.state"><UiIcon :name="due.state === 'overdue' ? 'alert' : 'clock'" :size="12" />{{ due.label }}</span>
          <span v-if="conversation.status === 'closed'" class="rounded-md bg-ink/[.06] px-1.5 py-0.5 text-muted">{{ t('inbox.closed') }}</span>
          <span v-if="snoozed" class="inline-flex items-center gap-1 rounded-md bg-ink/[.06] px-1.5 py-0.5 text-muted"><UiIcon name="clock" :size="12" />{{ t('inbox.snooze.until') }} <span dir="ltr">{{ snoozed }}</span></span>
          <span v-if="assigneeName" class="inline-flex items-center gap-1 rounded-md bg-ink/[.06] px-1.5 py-0.5 text-muted"><UiIcon name="user" :size="12" />{{ assigneeName }}</span>
          <span v-if="teamName" class="inline-flex max-w-32 items-center gap-1 rounded-md bg-ink/[.06] px-1.5 py-0.5 text-muted"><UiIcon name="building" :size="12" /><span class="truncate" dir="auto">{{ teamName }}</span></span>
          <span v-if="number && numberLabel" class="inline-flex max-w-36 items-center gap-1 rounded-md bg-ink/[.06] px-1.5 py-0.5 text-muted" :title="t('inbox.number.on', { name: numberLabel })" data-number-marker><span class="size-2 shrink-0 rounded-chip" :style="{ backgroundColor: numberTint }" aria-hidden="true" /><span class="sr-only">{{ t('inbox.number.label') }}:</span><span class="truncate" :dir="number.label ? 'auto' : 'ltr'">{{ numberLabel }}</span><span v-if="number.test">· {{ t('whatsapp.list.test') }}</span></span>
          <span v-if="conversation.window && !conversation.window.open && conversation.status !== 'closed'" class="inline-flex items-center gap-1 rounded-md bg-warning-bg px-1.5 py-0.5 text-warning"><UiIcon name="clock" :size="12" />{{ t('inbox.windowClosedShort') }}</span>
          <InboxTagChip v-for="tag in tags.slice(0, 2)" :key="tag.id" :tag="tag" class="!max-w-28" />
          <span v-if="tags.length > 2" class="text-muted" dir="ltr">+{{ tags.length - 2 }}</span>
        </span>
        <span class="sr-only">{{ unread ? t('shell.unreadCount', { n: unread }) : '' }}</span>
      </span>
    </NuxtLink>
  </div>
</template>
