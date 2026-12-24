<script setup lang="ts">
/**
 * A thin bar: how much of something is used or done (a budget, a risk score out of 100, a limit).
 *
 *   <UiProgress :value="41" :max="150" :label="t('costs.budget')" :value-text="t('costs.of', { used, total })" />
 *
 * `tone` colours the bar; never the only signal, so give `value-text` (what a screen reader says) and print the
 * numbers beside it. Not animated on a poll: only its width changes.
 */
const props = withDefaults(defineProps<{ value: number; max?: number; label: string; valueText?: string; tone?: 'indigo' | 'success' | 'warning' | 'danger' }>(), { max: 100, valueText: undefined, tone: 'indigo' })
const ratio = computed(() => (props.max > 0 ? Math.max(0, Math.min(1, props.value / props.max)) : 0))
</script>

<template>
  <div class="h-1.5 overflow-hidden rounded-pill bg-surface-sunken" role="progressbar" :aria-label="label" aria-valuemin="0" :aria-valuemax="max" :aria-valuenow="value" :aria-valuetext="valueText">
    <span class="block h-full origin-left rounded-pill transition-transform duration-glide rtl:origin-right" :class="{ indigo: 'bg-indigo', success: 'bg-success', warning: 'bg-risk-medium', danger: 'bg-danger' }[tone]" :style="{ transform: `scaleX(${ratio})` }" />
  </div>
</template>
