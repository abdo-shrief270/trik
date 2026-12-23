<script setup lang="ts">
import { isolate } from '../../inbox/utils/bidi'
import { besideStage, closeDay, closeIsLate, daysInStage, type Deal, type Stage } from '../utils/deals'

/**
 * One deal on the board (W14): a press opens it. With a mouse the card is dragged to a stage; everyone else moves it
 * from its "Move" menu, or on a phone with the buttons to the stage before and after.
 */
const props = defineProps<{ deal: Deal; stages: readonly Stage[]; task?: 'overdue' | 'today'; owner: string | null; reason: string | null; mayMove: boolean; phone: boolean; current: boolean }>()
const emit = defineEmits<{ open: []; move: [stage: Stage]; drag: [on: boolean] }>()
const { t, locale } = useI18n()
const { timeZone } = useWorkspaceSettings()
const when = useWhen()
const today = useMinuteClock()
const customer = computed(() => props.deal.contact.name || (props.deal.contact.phone ? formatPhone(props.deal.contact.phone) : '') || t('contacts.noName'))
const beside = computed(() => besideStage(props.stages, props.deal.stage_id))
const late = computed(() => closeIsLate(props.deal, todayIn(timeZone.value, new Date(today.value))))
const note = computed(() => {
  const d = props.deal
  if (d.status !== 'open') return [t(`crm.deals.closed.${d.status}`, { when: when(d.closed_at) }), props.reason].filter(Boolean).join(' · ')
  const days = daysInStage(d, today.value)
  return [
    d.expected_close_on ? t('crm.deals.closeBy', { when: closeDay(d.expected_close_on, locale.value, todayIn(timeZone.value)) }) : '',
    days ? t(`crm.deals.inStage.${pluralForm(days, locale.value)}`, { n: formatNumber(days, locale.value) }) : t('crm.deals.enteredToday'),
  ].filter(Boolean).join(' · ')
})
/** A press anywhere on the card opens it (the title is the button for the keyboard); its own buttons keep working. */
function press(e: MouseEvent) {
  if (!(e.target as HTMLElement).closest('button, a, [role="menu"]')) emit('open')
}
function start(e: DragEvent) {
  e.dataTransfer?.setData('text/plain', props.deal.title)
  if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move'
  emit('drag', true)
}
</script>

<template>
  <article class="group/deal relative rounded-card border bg-surface px-3 py-2.5" :class="[current ? 'border-indigo' : 'border-line', mayMove && !phone ? 'cursor-grab active:cursor-grabbing' : '']" :draggable="mayMove && !phone" :data-deal="deal.id" @dragstart="start" @dragend="emit('drag', false)" @click="press">
    <div class="flex items-start gap-1.5">
      <h3 class="min-w-0 flex-1 font-medium"><button type="button" class="w-full text-start break-words" @click="emit('open')"><bdi>{{ deal.title }}</bdi></button></h3>
      <bdi v-if="phone" class="shrink-0 font-semibold tabular-nums">{{ formatMoney({ amount: deal.value, currency: deal.currency }, locale) }}</bdi>
      <UiMenu v-else-if="mayMove" class="relative z-1" :label="t('crm.deals.moveOf', { deal: deal.title })" placement="end" width="w-52">
        <template #trigger="{ toggle, attrs }"><UiButton icon="more" variant="ghost" size="sm" class="-me-1.5 -mt-0.5" :label="t('crm.deals.moveOf', { deal: deal.title })" v-bind="attrs" @click="toggle" /></template>
        <template #default="{ close }">
          <p class="px-2.5 pt-1 pb-1.5 text-caption text-muted">{{ t('crm.deals.moveTo') }}</p>
          <UiMenuItem v-for="s in stages" :key="s.id" :checked="s.id === deal.stage_id" @click="close(); emit('move', s)"><bdi>{{ s.name }}</bdi></UiMenuItem>
        </template>
      </UiMenu>
    </div>
    <p class="mt-1 flex items-center gap-1.5"><UiAvatar :id="deal.contact.id" :name="customer" size="xs" /><span class="min-w-0 truncate"><bdi>{{ customer }}</bdi></span></p>
    <p v-if="task" class="mt-1.5"><UiChip :tone="task === 'overdue' ? 'bad' : 'warn'">{{ t(`crm.deals.task.${task}`) }}</UiChip></p>
    <p v-if="!phone" class="mt-1.5 flex items-center justify-between gap-2"><bdi class="font-semibold tabular-nums">{{ formatMoney({ amount: deal.value, currency: deal.currency }, locale) }}</bdi><span v-if="owner" :title="owner"><UiAvatar :id="deal.owner_id ?? undefined" :name="owner" size="xs" /><span class="sr-only">{{ t('crm.owner.is', { name: owner }) }}</span></span></p>
    <p class="mt-0.5 text-caption" :class="late ? 'text-danger' : 'text-muted'">{{ late ? `${t('crm.deals.late')} · ` : '' }}{{ note }}</p>
    <div v-if="phone" class="relative z-1 mt-2 flex items-center gap-2 border-t border-line-soft pt-2">
      <span class="flex min-w-0 flex-1 items-center gap-1.5 text-caption text-muted"><template v-if="owner"><UiAvatar :id="deal.owner_id ?? undefined" :name="owner" size="xs" /><span class="truncate"><bdi>{{ owner }}</bdi></span></template></span>
      <template v-if="mayMove">
        <UiButton v-if="beside.before" variant="secondary" size="lg" :aria-label="t('crm.deals.backTo', { stage: isolate(beside.before.name) })" @click="emit('move', beside.before)">{{ t('crm.deals.back') }}</UiButton>
        <UiButton v-if="beside.after" variant="secondary" size="lg" class="!border-indigo-soft !bg-indigo-soft !text-indigo-strong min-w-0" @click="emit('move', beside.after)"><span class="max-w-32 truncate">{{ t('crm.deals.forwardTo', { stage: isolate(beside.after.name) }) }}</span><UiIcon name="chevronRight" :size="14" /></UiButton>
      </template>
    </div>
  </article>
</template>
