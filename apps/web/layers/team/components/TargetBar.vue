<script setup lang="ts">
import { paceTone } from '../utils/team'

/** Progress to a target, with a mark where today is in the month: the bar past the mark is ahead. Without a target, the result alone. */
defineProps<{ label: string; value: string; target: string | null; progress: number | null; elapsed: number; showLabel?: boolean }>()
const { t } = useI18n()
const FILL = { success: 'bg-success', warning: 'bg-risk-medium', danger: 'bg-danger', indigo: 'bg-indigo' } as const
</script>

<template>
  <div>
    <p class="flex items-baseline gap-2 tabular-nums" :class="showLabel ? 'justify-between' : 'justify-end'"><span v-if="showLabel" class="text-caption text-muted">{{ label }}</span><span class="whitespace-nowrap"><bdi class="font-semibold">{{ value }}</bdi><span v-if="target" class="text-muted">{{ ' ' }}{{ t('reports.live.ofMax', { max: target }) }}</span></span></p>
    <div v-if="progress !== null" class="relative mt-1.5" role="progressbar" :aria-label="label" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="Math.min(100, Math.round(progress * 100))">
      <div class="h-1.5 overflow-hidden rounded-pill bg-surface-sunken"><div class="h-full rounded-pill" :class="FILL[paceTone(progress, elapsed)]" :style="{ width: `${Math.min(100, progress * 100)}%` }" /></div>
      <span v-if="elapsed > 0 && elapsed < 1" class="absolute -top-0.5 h-2.5 w-0.5 bg-ink" :style="{ insetInlineStart: `${elapsed * 100}%` }" />
    </div>
  </div>
</template>
