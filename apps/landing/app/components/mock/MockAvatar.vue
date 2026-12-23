<script setup lang="ts">
/** A customer's initial on one of the four avatar tints. */
const props = withDefaults(defineProps<{ name: string; tint?: number; size?: 'sm' | 'md' }>(), { tint: 0, size: 'md' })
const TINTS = ['bg-clay-bg text-clay', 'bg-success-bg text-success', 'bg-indigo-soft text-indigo-strong', 'bg-haze-bg text-haze']
const cls = computed(() => [TINTS[props.tint % TINTS.length], props.size === 'sm' ? 'size-6 text-[11px]' : 'size-8 text-[13px]'])
</script>

<template>
  <span class="grid flex-none place-items-center rounded-full font-semibold" :class="cls" aria-hidden="true">{{ name.charAt(0) }}</span>
</template>
