<script setup lang="ts">
import { taskGroup, type Task } from '../utils/tasks'
import type { Deal } from '../utils/deals'

/** One follow-up in the list: tick it done, or open it. */
const props = defineProps<{ task: Task; current: boolean; mayEdit: boolean; busy: boolean; deal: Deal | null | undefined; owner: string | null }>()
defineEmits<{ open: []; tick: [] }>()
const { t, locale } = useI18n()
const { timeZone } = useWorkspaceSettings()
const now = new Date()
const group = computed(() => (props.task.status === 'open' ? taskGroup(props.task.due_at, now, timeZone.value) : null))
const customer = computed(() => (props.task.contact ? props.task.contact.name || (props.task.contact.phone ? formatPhone(props.task.contact.phone) : '') || t('contacts.noName') : ''))
const time = (iso: string) => formatTime(iso, locale.value, timeZone.value)
const when = computed(() => {
  const x = props.task
  if (x.status === 'done') return t('crm.tasks.doneAt', { when: x.completed_at ? shown(x.completed_at) : '' })
  return shown(x.due_at)
})
function shown(iso: string): string {
  const day = todayIn(timeZone.value, new Date(iso))
  const today = todayIn(timeZone.value, now)
  if (day === today) return t('crm.tasks.todayAt', { time: time(iso) })
  if (day === addDays(today, 1)) return t('crm.tasks.tomorrowAt', { time: time(iso) })
  if (day === addDays(today, -1)) return t('crm.tasks.yesterdayAt', { time: time(iso) })
  return `${formatDate(iso, locale.value, 'short', timeZone.value)} ${time(iso)}`
}
const TONE = { overdue: 'bad', today: 'warn', week: 'mute', later: 'mute' } as const
/** The reminder, when it is not simply the due time. */
const reminder = computed(() => (props.task.status === 'open' && props.task.remind_at && props.task.remind_at !== props.task.due_at ? shown(props.task.remind_at) : ''))
</script>

<template>
  <div class="relative flex items-center gap-3 px-3.5 py-2.5" :class="current ? 'bg-surface-selected before:absolute before:inset-y-0 before:start-0 before:w-[3px] before:bg-indigo' : 'hover:bg-surface-hover'" :data-task="task.id">
    <button type="button" role="checkbox" :aria-checked="task.status === 'done'" :aria-label="t(task.status === 'open' ? 'crm.tasks.tick' : 'crm.tasks.untick', { task: task.title })" :disabled="!mayEdit || busy" class="relative z-1 grid size-[18px] shrink-0 place-items-center rounded-pill border-[1.5px] hit-44 disabled:cursor-not-allowed disabled:opacity-55" :class="task.status === 'done' ? 'border-success bg-success-bg text-success' : 'border-line-strong bg-surface hover:border-indigo'" @click="$emit('tick')">
      <UiIcon v-if="task.status === 'done'" name="check" :size="12" />
    </button>
    <div class="min-w-0 flex-1">
      <button type="button" class="block max-w-full truncate text-start font-medium after:absolute after:inset-0" :class="task.status === 'open' ? '' : 'text-muted line-through'" :aria-expanded="current" @click="$emit('open')"><bdi>{{ task.title }}</bdi></button>
      <p class="flex min-w-0 items-center gap-1.5 truncate text-caption text-muted">
        <template v-if="task.contact"><UiAvatar :id="task.contact.id" :name="customer" size="xs" class="scale-75" /><span class="truncate"><bdi>{{ customer }}</bdi></span></template>
        <template v-if="task.deal_id"><span v-if="task.contact" aria-hidden="true">·</span><span class="truncate text-indigo">{{ deal ? t('crm.tasks.dealIs', { deal: deal.title }) : t('crm.tasks.deal') }}</span></template>
        <template v-if="task.conversation_id"><span v-if="task.contact || task.deal_id" aria-hidden="true">·</span><span class="shrink-0">{{ t('crm.tasks.conversation') }}</span></template>
      </p>
    </div>
    <span v-if="reminder" class="inline-flex shrink-0 items-center gap-1 text-caption text-muted max-md:hidden"><UiIcon name="bell" :size="13" /><span class="sr-only">{{ t('crm.tasks.remind') }}</span>{{ reminder }}</span>
    <UiChip class="shrink-0" :tone="task.status === 'done' ? 'ok' : group ? TONE[group] : 'mute'">{{ when }}</UiChip>
    <span v-if="owner" class="shrink-0 max-md:hidden" :title="owner"><UiAvatar :id="task.owner_id" :name="owner" size="xs" /><span class="sr-only">{{ t('crm.owner.is', { name: owner }) }}</span></span>
  </div>
</template>
