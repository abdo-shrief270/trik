<script setup lang="ts">
/**
 * The three-tick mark (brand book): light background, Ink, or Indigo (app icon treatment).
 * The lime third tick appears only on the dark tones: lime is never used on a light background.
 *
 *   <BrandMark tone="ink" :size="18" />
 */
const props = withDefaults(defineProps<{ tone?: 'light' | 'ink' | 'indigo'; size?: number }>(), { tone: 'light', size: 32 })
const palettes = {
  light: ['var(--trik-color-mist)', 'var(--trik-color-dusk)', 'var(--trik-color-indigo)'],
  ink: ['var(--trik-color-mark-ink-1)', 'var(--trik-color-mark-ink-2)', 'var(--trik-color-lime)'],
  indigo: ['rgb(255 255 255 / .42)', 'rgb(255 255 255 / .78)', 'var(--trik-color-lime)'],
}
const paths = ['M3 19 L11 27 L27 9', 'M15 19 L23 27 L39 9', 'M27 19 L35 27 L51 9']
</script>

<template>
  <svg :width="size" :height="Math.round((size * 36) / 56)" viewBox="0 0 56 36" aria-hidden="true" class="shrink-0">
    <g fill="none" stroke-width="6" stroke-linecap="round" stroke-linejoin="round">
      <path v-for="(d, i) in paths" :key="i" :d="d" :style="{ stroke: palettes[props.tone][i] }" />
    </g>
  </svg>
</template>
