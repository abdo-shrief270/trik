<script setup lang="ts">
/**
 * A list its filters leave empty: which filters are on, a button to take each of the last ones off, and "Clear all".
 *
 *   <UiFilterNone :title="t('orders.empty.filtered')" :applied="applied" @remove="remove" @clear="clear" />
 */
const props = defineProps<{ title: string; applied: AppliedFilter[]; compact?: boolean }>()
defineEmits<{ remove: [id: string]; clear: [] }>()
const { t, locale } = useI18n()
// the narrowest guess: the last fields are the least used, and three buttons fit a phone
const ways = computed(() => (props.applied.length > 1 ? props.applied.slice(-3).reverse() : []))
</script>

<template>
  <UiEmptyState variant="filtered" :compact="compact" :title="title" :body="applied.length ? t('ui.filters.onList', { list: applied.map((a) => a.label).join(locale === 'ar' ? '، ' : ', ') }) : undefined" data-filters-none>
    <UiButton v-for="a in ways" :key="a.id" variant="secondary" size="sm" @click="$emit('remove', a.id)">{{ t('ui.filters.take', { label: a.label }) }}</UiButton>
    <UiButton :variant="ways.length ? 'ghost' : 'secondary'" size="sm" data-clear-filters @click="$emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
    <slot />
  </UiEmptyState>
</template>
