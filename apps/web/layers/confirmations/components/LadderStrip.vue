<script setup lang="ts">
import { ladderSteps, type Ladder, type LadderState, type LadderStep } from '../utils/ladder'

/**
 * WhatsApp → reminder → call → SMS, as four small steps (W3, W8): done (green), where it stands (indigo), what did not work
 * (red) and what has not happened (dashed). The words are its name for a screen reader and its hint for a mouse:
 * what each step did, and when the next one is due. Nothing for an order that was never asked.
 */
const props = defineProps<{ ladder: Ladder | null | undefined }>()
const { t } = useI18n()
const when = useWhen()
const steps = computed(() => ladderSteps(props.ladder))
const ICON = { whatsapp: 'chat', reminder: 'bell', call: 'call', sms: 'note' } as const satisfies Record<LadderStep, IconName>
const LOOK: Record<LadderState, string> = {
  done: 'border-success/40 bg-success-bg text-success', now: 'border-indigo bg-indigo-soft text-indigo-strong', problem: 'border-danger/50 bg-danger-bg text-danger', next: 'border-dashed border-outline text-muted/70',
}
const words = computed(() => {
  const l = props.ladder
  if (!l || !steps.value) return ''
  const said = steps.value.filter((s) => s.state !== 'next').map((s) => t(s.id === 'whatsapp' && s.state === 'now' && !l.messages_sent ? 'board.ladder.whatsapp.sending' : `board.ladder.${s.id}.${s.state}`, { n: l.reminders_sent, max: l.max_reminders }))
  if (l.next_at && ['whatsapp', 'reminder', 'call'].includes(l.step)) said.push(t('board.ladder.nextAt', { when: when(l.next_at) }))
  return said.join(' · ') || t('board.ladder.none')
})
</script>

<template>
  <span v-if="steps" class="inline-flex items-center gap-1" role="img" :aria-label="words" :title="words" data-ladder>
    <span v-for="s in steps" :key="s.id" class="grid size-[22px] place-items-center rounded-control border" :class="LOOK[s.state]" :data-step="s.id" :data-state="s.state"><UiIcon :name="ICON[s.id]" :size="12" /></span>
  </span>
</template>
