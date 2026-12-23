<script setup lang="ts">
/** The product screen of a feature's page (from 1024 px), with its three pins. */
defineProps<{ slug: FeatureSlug }>()
</script>

<template>
  <MockInbox v-if="slug === 'inbox'" />
  <MockBoard v-else-if="slug === 'confirmation'" />
  <MockOrder v-else-if="slug === 'risk'" />
  <MockOrders v-else />
</template>
