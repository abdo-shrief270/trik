<script setup lang="ts">
/** A score over the last weeks or months as a thin line (0 to 100). Decoration beside the average: the title names the first and the last. */
const props = defineProps<{ values: number[]; bad?: boolean; title?: string }>()
const W = 116
const H = 28
const points = computed(() => {
  const n = props.values.length
  const low = Math.min(50, ...props.values)
  return props.values.map((v, i) => [4 + (n === 1 ? W - 8 : (i / (n - 1)) * (W - 8)), 3 + (1 - (v - low) / Math.max(1, 100 - low)) * (H - 6)] as const)
})
const last = computed(() => points.value.at(-1))
</script>

<template>
  <svg v-if="values.length" :width="W" :height="H" dir="ltr" class="block" role="img" :aria-label="title">
    <polyline :points="points.map((p) => p.join(',')).join(' ')" fill="none" stroke-width="1.75" stroke-linejoin="round" stroke-linecap="round" :class="bad ? 'stroke-danger' : 'stroke-indigo'" />
    <circle v-if="last" :cx="last[0]" :cy="last[1]" r="2.25" :class="bad ? 'fill-danger' : 'fill-indigo'" />
  </svg>
</template>
