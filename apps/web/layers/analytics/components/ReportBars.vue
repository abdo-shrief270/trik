<script lang="ts">
import { barWidth } from '../utils/reports'

export interface ReportBar { key: string; label: string; value: number; display: string; hint?: string; note?: string }
</script>

<script setup lang="ts">
/**
 * A breakdown as labelled bars: one row per item, its value in words at the end, a bar for the eye, and a line under it
 * when there is something to say. The numbers are in the text, so the bars are decoration (`aria-hidden`).
 */
const props = withDefaults(defineProps<{ items: ReportBar[]; tone?: 'indigo' | 'success' | 'danger' | 'muted'; empty?: string; max?: number }>(), { tone: 'indigo', empty: undefined, max: undefined })
const top = computed(() => props.max ?? Math.max(0, ...props.items.map((i) => i.value)))
const FILL = { indigo: 'bg-indigo', success: 'bg-success', danger: 'bg-danger', muted: 'bg-line-strong' } as const
</script>

<template>
  <ul class="flex flex-col gap-3.5">
    <li v-for="i in items" :key="i.key">
      <div class="flex items-baseline justify-between gap-3">
        <span class="min-w-0 truncate"><bdi>{{ i.label }}</bdi></span>
        <span class="shrink-0 font-semibold tabular-nums"><bdi>{{ i.display }}</bdi><span v-if="i.hint" class="text-caption font-normal text-muted"> · <bdi>{{ i.hint }}</bdi></span></span>
      </div>
      <div class="mt-1.5 h-1.5 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><div class="h-full rounded-pill" :class="FILL[tone]" :style="{ width: `${barWidth(i.value, top)}%` }" /></div>
      <p v-if="i.note" class="mt-1 text-caption text-muted">{{ i.note }}</p>
    </li>
    <li v-if="!items.length && empty" class="text-muted">{{ empty }}</li>
  </ul>
</template>
