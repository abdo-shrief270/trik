<script setup lang="ts">
import { code128 } from '../utils/barcode'

/**
 * A Code 128 barcode as SVG: black bars on white, the quiet zone included, sized by its box (`preserveAspectRatio`
 * none keeps every module the same width). The value is printed under it by the label, not here.
 */
const props = defineProps<{ value: string; label: string }>()
const code = computed(() => code128(props.value))
</script>

<template>
  <svg v-if="code" role="img" :aria-label="label" :viewBox="`0 0 ${code.width} 10`" preserveAspectRatio="none" shape-rendering="crispEdges" class="block size-full" data-barcode>
    <rect x="0" y="0" :width="code.width" height="10" fill="white" />
    <rect v-for="(b, i) in code.bars" :key="i" :x="b[0]" y="0" :width="b[1]" height="10" fill="black" />
  </svg>
</template>
