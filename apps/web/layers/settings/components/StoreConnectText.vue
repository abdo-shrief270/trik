<script setup lang="ts">
/** One way to connect a store (S10): its mark, its name, and what happens; a link may follow in the slot. */
defineProps<{ platform: string; name: string; hint: string }>()
</script>

<template>
  <div class="flex min-w-0 flex-1 basis-64 items-start gap-2.5">
    <StoreMark :platform="platform" />
    <div class="min-w-0"><h3 class="font-medium">{{ name }}</h3><p class="text-caption text-muted">{{ hint }} <slot /></p></div>
  </div>
</template>
