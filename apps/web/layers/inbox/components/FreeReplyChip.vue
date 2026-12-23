<script setup lang="ts">
import { freeReplyState, type WindowLike } from '../utils/freeWindow'

/**
 * What a reply costs right now (#135), as one small chip by the composer: "Free reply for 5h 20m" (and how many
 * free messages the number has left this month, for people who see costs), "Template needed" once the 24 hours
 * are over, or a quiet "Paid reply" when the month's free messages are used up. The parent passes its own clock.
 */
const props = defineProps<{ window?: WindowLike | null; now: number; numberId?: string | null; /** Beside the countdown: without repeating the time. */ compact?: boolean }>()
const { t, locale } = useI18n()
const { meter } = useCostMeter()

const state = computed(() => freeReplyState(props.window, props.now))
const left = computed(() => {
  if (state.value?.kind !== 'free' || state.value.reason !== 'free_tier') return null
  return meter.value?.free_tier.find((f) => f.number_id === props.numberId)?.remaining ?? null
})
const time = computed(() => (state.value?.kind === 'free' ? t('inbox.freeReply.time', { h: state.value.hours, m: String(state.value.minutes).padStart(2, '0') }) : ''))
</script>

<template>
  <UiBadge v-if="state?.kind === 'template'" tone="warning" data-free-reply="template" :title="t('inbox.freeReply.templateHint')"><UiIcon name="clock" :size="13" />{{ t('inbox.freeReply.template') }}</UiBadge>
  <UiBadge v-else-if="state?.kind === 'free'" tone="success" data-free-reply="free" :title="`${t('inbox.freeReply.free', { time })}. ${t(`inbox.freeReply.why.${state.reason}`)}${left === null ? '' : ` ${t('inbox.freeReply.left', { n: formatNumber(left, locale) })}`}`">
    {{ compact ? t('inbox.freeReply.short') : t('inbox.freeReply.free', { time }) }}<template v-if="left !== null"> · {{ t(compact ? 'inbox.freeReply.leftShort' : 'inbox.freeReply.left', { n: formatNumber(left, locale) }) }}</template>
  </UiBadge>
  <UiBadge v-else-if="state?.kind === 'paid'" tone="neutral" data-free-reply="paid" :title="t('inbox.freeReply.paidHint')">{{ t('inbox.freeReply.paid') }}</UiBadge>
</template>
