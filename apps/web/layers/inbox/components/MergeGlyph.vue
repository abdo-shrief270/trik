<script setup lang="ts">
/**
 * The two glyphs of the merge screens the kit's icon set lacks (W63): `merge` (one line joining another) and
 * `swap` (two arrows). Drawn like `UiIcon` (24 px grid, current colour); decorative, so always next to words.
 */
withDefaults(defineProps<{ name: 'merge' | 'swap'; size?: number }>(), { size: 16 })
const PATHS = { merge: 'M6 4v5a5 5 0 0 0 5 5h8M15 10l4 4-4 4M6 20v-6', swap: 'M4 8h14l-3-3M20 16H6l3 3' } as const
</script>

<template>
  <svg :width="size" :height="size" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="shrink-0" :class="name === 'merge' ? 'rtl:-scale-x-100' : ''" aria-hidden="true">
    <path :d="PATHS[name]" />
  </svg>
</template>
