<script setup lang="ts">
import { barWidth } from '../utils/reports'

/** The days of a short period as tiny bars beside a number. Decoration: the report behind the row has every day. */
const props = withDefaults(defineProps<{ values: number[]; tone?: 'indigo' | 'success' | 'warning' }>(), { tone: 'indigo' })
const top = computed(() => Math.max(0, ...props.values))
const W = computed(() => (props.values.length > 10 ? 3 : 6))
const FILL = { indigo: 'fill-indigo', success: 'fill-success', warning: 'fill-warning' } as const
</script>

<template>
  <svg :width="values.length * (W + 2)" height="24" dir="ltr" aria-hidden="true" class="block">
    <rect v-for="(v, i) in values" :key="i" :x="i * (W + 2)" :y="24 - Math.max(2, barWidth(v, top) * 0.24)" :width="W" :height="Math.max(2, barWidth(v, top) * 0.24)" rx="1" :class="FILL[tone]" />
  </svg>
</template>
