<script setup lang="ts">
/**
 * The one hand-made live region in HQ (kit candidate: UiAnnounce). Pages never write `role="status"` themselves:
 * they pass one stable sentence per state here, and a screen reader hears it once, when the sentence changes.
 *
 *   <HqAnnounce :text="announcement" />            hidden: only for screen readers
 *   <HqAnnounce :text="searchLine" visible />      also on screen
 *
 * Never pass text that changes on a poll (a count, "2 minutes ago"): it would be read out on every refresh. Keep the
 * element mounted while the page lives (an empty `text` says nothing), so the first sentence is announced too.
 */
defineProps<{ text: string; visible?: boolean }>()
</script>

<template>
  <p role="status" :class="visible ? '' : 'sr-only'">{{ text }}</p>
</template>
