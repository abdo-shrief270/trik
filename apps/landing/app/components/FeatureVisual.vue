<script setup lang="ts">
/** `pins`: the numbers that tie the card to the three points under it (a feature's own page, on a phone). */
defineProps<{ slug: FeatureSlug; pins?: boolean }>()
</script>

<template>
  <VisualConfirm v-if="slug === 'confirmation'" :pins="pins" />
  <VisualRisk v-else-if="slug === 'risk'" :pins="pins" />
  <VisualInbox v-else-if="slug === 'inbox'" :pins="pins" />
  <VisualStores v-else :pins="pins" />
</template>
