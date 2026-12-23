<script setup lang="ts">
/**
 * The flat three-tick mark. `tone`: `light` (on a light surface: the third tick is indigo), `ink` (on night) and
 * `indigo` (on the indigo tile): on those two the third tick is lime. `tile` (the app icon: an indigo rounded square
 * with the mark inside) is what the rail, the sign-in pages and the favicon show; it reads the same in both themes.
 * The mark is never mirrored in Arabic. The 3D drawing is UiTrik3D; below 40 px always use this one.
 *
 *   <BrandMark tone="tile" :size="32" />
 *   <BrandMark tone="ink" :size="18" />
 */
const props = withDefaults(defineProps<{ tone?: 'light' | 'ink' | 'indigo' | 'tile' | 'current'; size?: number; label?: string }>(), { tone: 'light', size: 32, label: undefined })
const palettes = {
  light: ['var(--trik-color-mist)', 'var(--trik-color-dusk)', 'var(--trik-color-indigo-text)'],
  ink: ['var(--trik-color-mark-ink-1)', 'var(--trik-color-mark-ink-2)', 'var(--trik-color-lime)'],
  indigo: ['rgb(255 255 255 / .42)', 'rgb(255 255 255 / .78)', 'var(--trik-color-lime)'],
  tile: ['rgb(255 255 255 / .42)', 'rgb(255 255 255 / .78)', 'var(--trik-color-lime)'],
  // one colour, three strengths: the Trik'd chip (ink on lime)
  current: ['currentColor', 'currentColor', 'currentColor'],
}
const opacity = { light: [1, 1, 1], ink: [1, 1, 1], indigo: [1, 1, 1], tile: [1, 1, 1], current: [0.35, 0.6, 1] }
const paths = ['M3 19 L11 27 L27 9', 'M15 19 L23 27 L39 9', 'M27 19 L35 27 L51 9']
</script>

<template>
  <svg v-if="tone === 'tile'" :width="size" :height="size" viewBox="0 0 32 32" class="shrink-0" :role="label ? 'img' : undefined" :aria-label="label" :aria-hidden="label ? undefined : 'true'">
    <rect width="32" height="32" rx="9" style="fill: var(--trik-color-3d-slab)" />
    <g transform="translate(3.4 9.6) scale(0.45)" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round">
      <path v-for="(d, i) in paths" :key="i" :d="d" :style="{ stroke: palettes.tile[i] }" />
    </g>
  </svg>
  <svg v-else :width="size" :height="Math.round((size * 36) / 56)" viewBox="0 0 56 36" class="shrink-0" :role="label ? 'img' : undefined" :aria-label="label" :aria-hidden="label ? undefined : 'true'">
    <g fill="none" stroke-width="6" stroke-linecap="round" stroke-linejoin="round">
      <path v-for="(d, i) in paths" :key="i" :d="d" class="ui-trik-tick" :style="{ stroke: palettes[props.tone][i], opacity: opacity[props.tone][i] }" />
    </g>
  </svg>
</template>
