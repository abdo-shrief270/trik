<script setup lang="ts">
/** The full-width notice under a top bar: what is true about this page right now, and the one thing to do about it. Not a live region. */
withDefaults(defineProps<{ tone?: 'info' | 'warning' | 'danger' | 'neutral'; icon?: IconName }>(), { tone: 'info', icon: undefined })
const look = { info: 'border-indigo-soft bg-surface-selected text-indigo-strong', warning: 'border-warning/25 bg-warning-bg text-warning', danger: 'border-danger/25 bg-danger-bg text-danger', neutral: 'border-line bg-surface-page text-soft' }
const icons = { info: 'check', warning: 'alert', danger: 'ban', neutral: 'info' } as const
</script>

<template>
  <div class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b px-gutter py-2.5" :class="look[tone]">
    <UiIcon :name="icon ?? icons[tone]" :size="16" class="shrink-0" />
    <div class="min-w-0 flex-1 break-words"><slot /></div>
    <div v-if="$slots.action" class="flex flex-wrap gap-2 max-md:basis-full max-md:ps-7"><slot name="action" /></div>
  </div>
</template>
