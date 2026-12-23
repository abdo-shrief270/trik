<script setup lang="ts">
/**
 * The message as the customer will see it in WhatsApp: the template's text with its values filled in, on the
 * chat's background, with its buttons as rows under the bubble.
 */
defineProps<{ header?: string | null; body: string; footer?: string | null; buttons?: string[] }>()
</script>

<template>
  <div class="rounded-card bg-surface-sunken p-3">
    <div class="rounded-card bg-surface px-3 py-2.5 text-body leading-relaxed border border-line-soft">
      <p v-if="header" class="mb-1 font-semibold" dir="auto">{{ header }}</p>
      <p class="break-words whitespace-pre-wrap" dir="auto">{{ body }}</p>
      <p v-if="footer" class="mt-1 text-caption text-muted" dir="auto">{{ footer }}</p>
      <ul v-if="buttons?.length" class="mt-2.5">
        <li v-for="b in buttons" :key="b" class="border-t border-line-soft py-2 text-center font-medium text-indigo" dir="auto">{{ b }}</li>
      </ul>
    </div>
  </div>
</template>
