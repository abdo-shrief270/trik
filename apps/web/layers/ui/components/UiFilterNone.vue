<script setup lang="ts">
/**
 * A list its filters leave empty: which filters are on, a button to take each of the last ones off, and "Clear all".
 *
 *   <UiFilterNone :title="t('orders.empty.filtered')" :applied="applied" :leaves="leaves" @remove="remove" @clear="clear" />
 *
 * `leaves`: how many rows come back without a filter, by its chip's id (useWaysOut); shown as the numbers arrive. A filter that brings
 * nothing back is no way out: its button goes when another one does.
 */
const props = defineProps<{ title: string; applied: AppliedFilter[]; leaves?: Readonly<Record<string, WayOut>>; compact?: boolean }>()
defineEmits<{ remove: [id: string]; clear: [] }>()
const { t, locale } = useI18n()
const ways = computed(() => {
  const all = waysOut(props.applied)
  return all.some((a) => props.leaves?.[a.id]?.n) ? all.filter((a) => props.leaves?.[a.id]?.n !== 0) : all
})
/** What was searched for brings its own quotation marks. A name in the other script keeps to itself, so the number after it stays after it. */
const bare = (label: string) => `\u2068${label.replace(/^"(.*)"$/, '$1')}\u2069`
</script>

<template>
  <UiEmptyState variant="filtered" :compact="compact" :title="title" :body="applied.length ? t('ui.filters.onList', { list: applied.map((a) => a.label).join(locale === 'ar' ? '، ' : ', ') }) : undefined" data-filters-none>
    <UiButton v-for="a in ways" :key="a.id" variant="secondary" size="sm" data-way-out @click="$emit('remove', a.id)">{{ leaves?.[a.id] ? t('ui.filters.takeLeaves', { label: bare(a.label), count: leaves[a.id]!.words }) : t('ui.filters.take', { label: bare(a.label) }) }}</UiButton>
    <UiButton :variant="ways.length ? 'ghost' : 'secondary'" size="sm" data-clear-filters @click="$emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
    <slot />
  </UiEmptyState>
</template>
