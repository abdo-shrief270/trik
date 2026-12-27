<script setup lang="ts">
/**
 * A list its filters leave empty: which filters are on, a button to take each of the last ones off, and "Clear all".
 *
 *   <UiFilterNone :title="t('orders.empty.filtered')" :applied="applied" :leaves="leaves" @remove="remove" @clear="clear" />
 *
 * `leaves`: how many rows come back without a filter, in words, by its chip's id (useWaysOut); shown as the numbers arrive.
 */
const props = defineProps<{ title: string; applied: AppliedFilter[]; leaves?: Readonly<Record<string, string>>; compact?: boolean }>()
defineEmits<{ remove: [id: string]; clear: [] }>()
const { t, locale } = useI18n()
const ways = computed(() => waysOut(props.applied))
/** What was searched for brings its own quotation marks. */
const bare = (label: string) => label.replace(/^"(.*)"$/, '$1')
</script>

<template>
  <UiEmptyState variant="filtered" :compact="compact" :title="title" :body="applied.length ? t('ui.filters.onList', { list: applied.map((a) => a.label).join(locale === 'ar' ? '، ' : ', ') }) : undefined" data-filters-none>
    <UiButton v-for="a in ways" :key="a.id" variant="secondary" size="sm" data-way-out @click="$emit('remove', a.id)">{{ leaves?.[a.id] ? t('ui.filters.takeLeaves', { label: bare(a.label), count: leaves[a.id] }) : t('ui.filters.take', { label: bare(a.label) }) }}</UiButton>
    <UiButton :variant="ways.length ? 'ghost' : 'secondary'" size="sm" data-clear-filters @click="$emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
    <slot />
  </UiEmptyState>
</template>
