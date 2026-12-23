<script setup lang="ts">
/** A small whole number with one-less and one-more buttons (44 px on touch): the pieces of a returned item. */
const props = withDefaults(defineProps<{ label: string; min?: number; max?: number }>(), { min: 1, max: 999 })
const value = defineModel<number>({ required: true })
const { t, locale } = useI18n()
const step = (by: number) => (value.value = Math.min(props.max, Math.max(props.min, value.value + by)))
</script>

<template>
  <div role="group" :aria-label="label" class="inline-flex shrink-0 items-center rounded-control border border-line-strong">
    <UiButton size="sm" variant="ghost" icon="minus" :label="t('create.qtyLess')" :disabled="value <= min" @click="step(-1)" />
    <output class="min-w-6 text-center font-semibold tabular-nums">{{ formatNumber(value, locale) }}</output>
    <UiButton size="sm" variant="ghost" icon="plus" :label="t('create.qtyMore')" :disabled="value >= max" @click="step(1)" />
  </div>
</template>
