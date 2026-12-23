<script setup lang="ts">
/**
 * The flat three-tick mark, drawn from the same tokens as the kit's BrandMark (apps/web/layers/ui).
 * `tone`: `tile` (the app icon: an indigo rounded square with the mark inside; the header and footer logo),
 * `light` (on a light surface: three indigo strengths, as on an order card), `indigo` (on the indigo band: the third
 * tick is lime). `draw` animates the ticks in one after another; `ticks` shows only the first N (sent, read, Trik'd).
 * Lime is the third tick on indigo and on the tile only. The mark is never mirrored in Arabic.
 */
const props = withDefaults(defineProps<{ tone?: 'light' | 'indigo' | 'tile'; draw?: boolean; ticks?: 1 | 2 | 3; size?: number }>(), {
  tone: 'light',
  draw: false,
  ticks: 3,
  size: 32,
})

const palettes = {
  light: ['var(--trik-color-indigo-soft-border)', 'var(--trik-color-3d-tick-1)', 'var(--trik-color-indigo-text)'],
  indigo: ['rgb(255 255 255 / .42)', 'rgb(255 255 255 / .78)', 'var(--trik-color-lime)'],
  tile: ['rgb(255 255 255 / .42)', 'rgb(255 255 255 / .78)', 'var(--trik-color-lime)'],
}
const colors = computed(() => palettes[props.tone])
const paths = ['M3 19 L11 27 L27 9', 'M15 19 L23 27 L39 9', 'M27 19 L35 27 L51 9']
</script>

<template>
  <svg v-if="tone === 'tile'" :width="size" :height="size" viewBox="0 0 32 32" aria-hidden="true" class="shrink-0">
    <rect width="32" height="32" rx="9" style="fill: var(--trik-color-3d-slab)" />
    <g transform="translate(3.4 9.6) scale(0.45)" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round">
      <path v-for="(d, i) in paths" :key="i" :d="d" :style="{ stroke: colors[i] }" />
    </g>
  </svg>
  <svg v-else :width="size" :height="Math.round((size * 24) / 54)" viewBox="0 6 54 24" aria-hidden="true" :class="{ 'tick-draw': draw }" class="shrink-0">
    <g fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round">
      <path v-for="(d, i) in paths.slice(0, ticks)" :key="i" :d="d" :style="{ stroke: colors[i] }" />
    </g>
  </svg>
</template>
