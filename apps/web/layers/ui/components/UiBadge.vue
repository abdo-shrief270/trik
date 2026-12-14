<script setup lang="ts">
/**
 * A status chip or a count. Lime is only for a confirmed order and never on light: there is no lime tone here
 * (the "Trik'd" label uses `tone="ink"` with a BrandMark).
 *
 *   <UiBadge tone="warning">{{ t('order.status.pending') }}</UiBadge>
 *   <UiBadge :count="unread" tone="indigo" />
 */
const props = withDefaults(defineProps<{ tone?: 'neutral' | 'indigo' | 'info' | 'success' | 'warning' | 'danger' | 'ink'; count?: number; max?: number }>(), {
  tone: 'neutral',
  count: undefined,
  max: 99,
})
const text = computed(() => (props.count !== undefined && props.count > props.max ? `${props.max}+` : props.count))
</script>

<template>
  <span
    class="inline-flex items-center gap-1 rounded-chip font-semibold whitespace-nowrap"
    :class="[
      count !== undefined ? 'h-5 min-w-5 justify-center px-1.5 text-micro tabular-nums' : 'px-2.5 py-0.5 text-caption',
      {
        neutral: 'bg-ink/[.06] text-ink',
        indigo: 'bg-indigo text-white',
        info: 'bg-info-bg text-info',
        success: 'bg-success-bg text-success',
        warning: 'bg-warning-bg text-warning',
        danger: 'bg-danger-bg text-danger',
        ink: 'bg-ink text-white',
      }[tone],
    ]"
  >
    <template v-if="count !== undefined">{{ text }}</template>
    <slot v-else />
  </span>
</template>
