<script setup lang="ts">
import TrikMark from './TrikMark.vue'

// The page's name is in Shopify's own title bar (s-page heading); this is the line under it, beside Trik's mark.
defineProps<{ text: string }>()
</script>

<template>
  <div class="page-top">
    <TrikMark :size="28" />
    <s-text color="subdued">{{ text }}</s-text>
  </div>
</template>
