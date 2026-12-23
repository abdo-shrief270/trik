<script setup lang="ts">
/** The row of filters under a page's top bar. */
defineProps<{ label: string }>()
</script>

<template>
  <div role="group" :aria-label="label" class="flex shrink-0 flex-wrap items-center gap-2 border-b border-line px-gutter py-2.5">
    <slot />
    <div v-if="$slots.end" class="ms-auto text-caption text-muted"><slot name="end" /></div>
  </div>
</template>
