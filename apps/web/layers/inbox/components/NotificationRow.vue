<script setup lang="ts">
import { describeNotification, notifyAction, notifyTime, type ApiNotification, type NotifyAccess, type NotifyRoute, type NotifyTone } from '../utils/notifications'

/**
 * One notification (W64, X5): an icon by kind, what happened, a detail line, the time, the unread dot and, for an
 * order that needs someone, one button. The row is a link only when `to` is set (the caller decides, from the
 * person's permissions and the workspace's features); an unread row that leads nowhere is a button that marks it read.
 */
const props = defineProps<{ item: ApiNotification; to: NotifyRoute | null; timeZone: string; access: NotifyAccess; /** Its order is being confirmed. */ busy?: boolean }>()
const emit = defineEmits<{ open: [ApiNotification]; read: [ApiNotification]; confirm: [ApiNotification, string] }>()
const { t, locale } = useI18n()
const NuxtLink = resolveComponent('NuxtLink')

const isolated = (params: Record<string, string> = {}) => Object.fromEntries(Object.entries(params).map(([k, v]) => [k, isolate(v)]))
const says = computed(() => describeNotification(props.item, (n) => `#${orderNo(n)}`, (m) => formatMoney(m, locale.value)))
const detail = computed(() => says.value.detail.map((p) => ('text' in p ? isolate(p.text) : t(p.key, isolated(p.params)))).join(' · '))
const action = computed(() => notifyAction(props.item, props.to, props.access))
const tones: Record<NotifyTone, string> = {
  indigo: 'bg-indigo-soft text-indigo-strong',
  neutral: 'bg-surface-sunken text-soft',
  success: 'bg-success-bg text-success',
  danger: 'bg-danger-bg text-danger',
}
// a link where it leads somewhere; a button while there is something to mark; otherwise plain text
const tag = computed(() => (props.to ? NuxtLink : props.item.read ? 'div' : 'button'))
const attrs = computed(() => (props.to ? { to: props.to } : props.item.read ? {} : { type: 'button' }))
function press() {
  if (props.to) emit('open', props.item)
  else if (!props.item.read) emit('read', props.item)
}
</script>

<template>
  <li class="flex items-start gap-2.5 border-b border-line-soft px-3.5 py-2.5" :class="item.read ? '' : 'bg-surface-selected'" :data-unread="!item.read || undefined">
    <span class="grid size-7.5 shrink-0 place-items-center rounded-pill" :class="tones[says.tone]" aria-hidden="true">
      <UiIcon v-if="says.icon" :name="says.icon" :size="15" />
      <span v-else class="font-semibold leading-none">{{ says.glyph }}</span>
    </span>
    <component
      :is="tag"
      v-bind="attrs"
      class="block min-w-0 flex-1 rounded-control text-start text-ink"
      :class="to || !item.read ? 'hover:text-indigo-strong' : ''"
      @click="press"
    >
      <span class="block break-words" :class="item.read ? 'font-medium' : 'font-semibold'">{{ t(says.title.key, isolated(says.title.params)) }}</span>
      <span v-if="detail" class="line-clamp-2 text-caption break-words text-muted">{{ detail }}</span>
      <time class="mt-0.5 block text-caption text-muted tabular-nums" :datetime="item.created_at">{{ notifyTime(item.created_at, locale, timeZone) }}</time>
      <span v-if="!item.read" class="sr-only">{{ t('notify.unreadOne') }}</span>
    </component>
    <UiButton v-if="action?.confirm" size="sm" variant="secondary" class="shrink-0 max-md:min-h-11" :loading="busy" data-notify-confirm @click="emit('confirm', item, action.confirm)">{{ t(action.key) }}</UiButton>
    <UiButton v-else-if="action" size="sm" variant="secondary" class="shrink-0 max-md:min-h-11" :to="action.to" @click="emit('open', item)">{{ t(action.key) }}</UiButton>
    <span class="mt-1.5 size-2 shrink-0 rounded-pill" :class="item.read ? '' : 'bg-indigo'" :title="item.read ? undefined : t('notify.unreadOne')" aria-hidden="true" />
  </li>
</template>
