<script setup lang="ts">
/**
 * A status chip or a count: the older name of UiChip, kept so existing screens keep working (new code uses UiChip
 * for a status and `UiBadge :count` for a count). The "Trik'd" chip is `<UiChip tone="trik">`.
 *
 *   <UiBadge tone="warning">{{ t('order.status.pending') }}</UiBadge>
 *   <UiBadge :count="unread" tone="indigo" />
 */
const props = withDefaults(defineProps<{ tone?: 'neutral' | 'indigo' | 'info' | 'success' | 'warning' | 'danger' | 'ink' | 'alert'; count?: number; max?: number }>(), {
  tone: 'neutral',
  count: undefined,
  max: 99,
})
const text = computed(() => (props.count !== undefined && props.count > props.max ? `${props.max}+` : props.count))
</script>

<template>
  <span
    class="inline-flex items-center gap-1 whitespace-nowrap"
    :class="[
      count !== undefined ? 'h-4 min-w-4 justify-center rounded-pill px-1 text-micro font-bold tabular-nums' : 'rounded-chip px-1.5 text-xs/5 font-medium',
      {
        neutral: 'bg-surface-sunken text-soft',
        indigo: 'bg-indigo text-white',
        info: 'bg-info-bg text-info',
        success: 'bg-success-bg text-success',
        warning: 'bg-warning-bg text-warning',
        danger: 'bg-danger-bg text-danger',
        ink: 'bg-surface-inverse text-white',
        alert: 'bg-alert text-white',
      }[tone],
    ]"
  >
    <template v-if="count !== undefined">{{ text }}</template>
    <slot v-else />
  </span>
</template>
