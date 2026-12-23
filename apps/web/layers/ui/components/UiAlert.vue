<script setup lang="ts">
import type { PropType } from 'vue'

/**
 * An inline callout: something the seller should know (info), a success, a warning or a problem, with an optional
 * action. It sits in the page flow (a toast is for the result of an action; UiErrorState is for a failed load).
 *
 *   <UiAlert tone="warning" :title="t('whatsapp.pendingTitle')">
 *     {{ t('whatsapp.pendingBody') }}
 *     <template #action><UiButton size="sm" variant="secondary" to="/settings/whatsapp">{{ t('x.review') }}</UiButton></template>
 *   </UiAlert>
 *
 * Not announced by default. Set `live` only for a message that appears because of what the user just did, and never
 * around text that refreshes on a poll: `polite` (role="status") or `assertive` (role="alert").
 */
defineProps({
  tone: { type: String as PropType<'info' | 'success' | 'warning' | 'danger'>, default: 'info' },
  title: { type: String, default: undefined },
  dismissible: { type: Boolean, default: false },
  live: { type: String as PropType<'off' | 'polite' | 'assertive'>, default: 'off' },
  icon: { type: String as PropType<IconName>, default: undefined },
})
defineEmits<{ dismiss: [] }>()
const { t } = useI18n()
const icons = { info: 'info', success: 'checkCircle', warning: 'alert', danger: 'alert' } as const
</script>

<template>
  <div
    class="flex items-start gap-2.5 rounded-card border px-3.5 py-2.5 text-body"
    :class="TONE_PANEL[tone]"
    :role="live === 'assertive' ? 'alert' : live === 'polite' ? 'status' : undefined"
  >
    <UiIcon :name="icon ?? icons[tone]" :size="16" class="mt-[3px]" />
    <div class="min-w-0 flex-1">
      <p v-if="title" class="font-semibold">{{ title }}</p>
      <div v-if="$slots.default" :class="{ 'mt-0.5': title }"><slot /></div>
      <div v-if="$slots.action" class="mt-2 flex flex-wrap items-center gap-2"><slot name="action" /></div>
    </div>
    <button v-if="dismissible" type="button" class="relative -me-1 grid size-6 shrink-0 place-items-center rounded-chip hit-44 hover:bg-ink/10" :aria-label="t('ui.dismiss')" @click="$emit('dismiss')">
      <UiIcon name="x" :size="16" />
    </button>
  </div>
</template>
