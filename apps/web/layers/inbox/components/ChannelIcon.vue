<script setup lang="ts">
import type { InboxChannel } from '../utils/tools'

/**
 * A conversation's channel as a small glyph (WhatsApp, Instagram, Messenger, the website chat). The kit's icon set
 * has no channel marks, so these four live here. Always give it a `label` unless the channel's name is beside it.
 */
const props = withDefaults(defineProps<{ channel?: InboxChannel | string | null; size?: number; label?: string }>(), { channel: 'whatsapp', size: 14, label: undefined })
const PATHS: Record<string, string> = {
  whatsapp: 'M12 4a8 8 0 0 0-7 11.9L4 20l4.1-1A8 8 0 1 0 12 4z',
  instagram: 'M8 3h8a5 5 0 0 1 5 5v8a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5V8a5 5 0 0 1 5-5zM12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7zM17 7h.01',
  messenger: 'M12 3a9 9 0 0 0-7.1 14.5L4 21l3.7-1A9 9 0 1 0 12 3zM7.5 13.5l3-3 2.5 2 3.5-3',
  webchat: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20',
}
const TONE: Record<string, string> = { whatsapp: 'text-success', instagram: 'text-tag-pink', messenger: 'text-info', webchat: 'text-muted' }
const key = computed(() => (props.channel && PATHS[props.channel] ? props.channel : 'whatsapp'))
</script>

<template>
  <svg :width="size" :height="size" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="shrink-0" :class="TONE[key]" :role="label ? 'img' : undefined" :aria-label="label" :aria-hidden="label ? undefined : 'true'">
    <path :d="PATHS[key]" />
  </svg>
</template>
