<script setup lang="ts">
/** The message as the customer will see it: the template's text with its values filled in. */
defineProps<{ header?: string | null; body: string; footer?: string | null; buttons?: string[] }>()
</script>

<template>
  <div class="rounded-card rounded-ee-control bg-indigo-soft px-4 py-3 text-body leading-relaxed">
    <p v-if="header" class="mb-1 font-bold" dir="auto">{{ header }}</p>
    <p class="break-words whitespace-pre-wrap" dir="auto">{{ body }}</p>
    <p v-if="footer" class="mt-1 text-caption text-muted" dir="auto">{{ footer }}</p>
    <div v-if="buttons?.length" class="mt-2.5 flex flex-wrap gap-1.5">
      <span v-for="b in buttons" :key="b" class="rounded-control border border-indigo/25 bg-surface px-3 py-1 text-sm font-semibold text-indigo-strong" dir="auto">{{ b }}</span>
    </div>
  </div>
</template>
