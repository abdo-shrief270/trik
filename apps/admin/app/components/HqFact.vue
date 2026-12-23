<script setup lang="ts">
/** One row of HqFacts. */
defineProps<{ label: string; value?: string | number | null }>()
</script>

<template>
  <div class="flex items-baseline justify-between gap-3 py-2 first:pt-0.5 last:pb-0">
    <dt class="shrink-0 text-muted">{{ label }}</dt>
    <dd class="min-w-0 text-end font-medium break-words"><slot><bdi>{{ value ?? '–' }}</bdi></slot></dd>
  </div>
</template>
