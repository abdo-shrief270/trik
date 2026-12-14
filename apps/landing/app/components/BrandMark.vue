<script setup lang="ts">
/**
 * The three-tick mark (brand book, logo). On light: grey, grey, indigo. On ink: dark, mid, lime.
 * `draw` animates the ticks in one after another; `ticks` shows only the first N (sent / read / Trik'd).
 */
const props = withDefaults(defineProps<{ tone?: 'light' | 'ink' | 'indigo'; draw?: boolean; ticks?: 1 | 2 | 3; size?: number }>(), {
  tone: 'light',
  draw: false,
  ticks: 3,
  size: 40,
})

// The same token colours as the kit's BrandMark. Lime is the third tick on the dark tones only: never on light.
const palettes = {
  light: ['var(--trik-color-mist)', 'var(--trik-color-dusk)', 'var(--trik-color-indigo)'],
  ink: ['var(--trik-color-mark-ink-1)', 'var(--trik-color-mark-ink-2)', 'var(--trik-color-lime)'],
  indigo: ['rgb(255 255 255 / .42)', 'rgb(255 255 255 / .78)', 'var(--trik-color-lime)'],
}
const colors = computed(() => palettes[props.tone])
const paths = ['M3 19 L11 27 L27 9', 'M15 19 L23 27 L39 9', 'M27 19 L35 27 L51 9']
</script>

<template>
  <svg
    :width="size"
    :height="Math.round((size * 36) / 56)"
    viewBox="0 0 56 36"
    aria-hidden="true"
    :class="{ 'tick-draw': draw }"
    class="shrink-0"
  >
    <g fill="none" stroke-width="6" stroke-linecap="round" stroke-linejoin="round">
      <path v-for="(d, i) in paths.slice(0, ticks)" :key="i" :d="d" :style="{ stroke: colors[i] }" />
    </g>
  </svg>
</template>
