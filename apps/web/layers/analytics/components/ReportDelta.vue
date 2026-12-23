<script setup lang="ts">
import type { ReportDeltaText } from '../composables/useReportText'

/** A change against the period before: a triangle for its direction, the size in words, green or red for good or bad news. */
defineProps<{ delta: ReportDeltaText }>()
const { t } = useI18n()
</script>

<template>
  <span class="inline-flex items-center gap-1 whitespace-nowrap tabular-nums" :class="{ good: 'text-success', bad: 'text-danger', flat: 'text-muted' }[delta.tone]">
    <svg v-if="delta.sign" viewBox="0 0 10 8" class="h-2 w-2.5 shrink-0 fill-current" role="img" :aria-label="t(delta.sign > 0 ? 'reports.compare.up' : 'reports.compare.down')"><path :d="delta.sign > 0 ? 'M5 0l5 8H0z' : 'M5 8L0 0h10z'" /></svg>
    <bdi>{{ delta.text }}</bdi>
  </span>
</template>
