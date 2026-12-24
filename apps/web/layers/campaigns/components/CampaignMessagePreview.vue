<script setup lang="ts">
/** The message as the customer will see it in WhatsApp: the template's text with its values filled in, on a chat-like ground. */
defineProps<{ header?: string | null; body: string; footer?: string | null; buttons?: string[] }>()
</script>

<template>
  <div class="rounded-card bg-surface-sunken p-3 text-body">
    <div class="rounded-card border border-line bg-surface px-3 pt-2.5">
      <p v-if="header" class="mb-1 font-semibold break-words" dir="auto">{{ header }}</p>
      <p class="pb-2.5 break-words whitespace-pre-wrap" dir="auto">{{ body }}</p>
      <p v-if="footer" class="pb-2.5 text-caption text-muted" dir="auto">{{ footer }}</p>
      <p v-for="b in buttons ?? []" :key="b" class="border-t border-line-soft py-2 text-center font-medium text-indigo" dir="auto">{{ b }}</p>
    </div>
  </div>
</template>
