<script setup lang="ts">
/**
 * A spinner in the current text colour (20 px unless `size` says otherwise). Decorative: the busy control carries
 * aria-busy (UiButton does). Never a full-page spinner: a page that loads shows its skeleton.
 *
 *   <UiSpinner class="text-indigo" />
 */
withDefaults(defineProps<{ size?: number }>(), { size: 20 })
</script>

<template>
  <svg class="animate-spin" :width="size" :height="size" viewBox="0 0 24 24" fill="none" aria-hidden="true">
    <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".25" stroke-width="3" />
    <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
  </svg>
</template>
