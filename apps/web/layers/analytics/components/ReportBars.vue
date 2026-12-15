<script setup lang="ts">
import { barWidth } from '../utils/reports'

/**
 * A breakdown as labelled bars: one row per item, its value in words at the end, a bar for the eye. The numbers
 * are in the text, so the bars are decoration (`aria-hidden`). Tones come from the tokens; never lime.
 */
export interface ReportBar { key: string; label: string; value: number; display: string; hint?: string }
const props = withDefaults(defineProps<{ items: ReportBar[]; tone?: 'indigo' | 'success' | 'danger' | 'muted'; empty?: string; max?: number }>(), { tone: 'indigo', empty: undefined, max: undefined })
const top = computed(() => props.max ?? Math.max(0, ...props.items.map((i) => i.value)))
const FILL = { indigo: 'bg-indigo', success: 'bg-success', danger: 'bg-danger', muted: 'bg-line-strong' } as const
</script>

<template>
  <ul class="flex flex-col gap-3 text-sm">
    <li v-for="i in items" :key="i.key">
      <div class="flex items-baseline justify-between gap-3">
        <span class="min-w-0 truncate"><bdi>{{ i.label }}</bdi></span>
        <span class="shrink-0 font-semibold tabular-nums"><bdi>{{ i.display }}</bdi><span v-if="i.hint" class="ms-2 font-normal text-muted"><bdi>{{ i.hint }}</bdi></span></span>
      </div>
      <div class="mt-1 h-2 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-2 rounded-chip" :class="FILL[tone]" :style="{ width: `${barWidth(i.value, top)}%` }" /></div>
    </li>
    <li v-if="!items.length && empty" class="text-muted">{{ empty }}</li>
  </ul>
</template>
