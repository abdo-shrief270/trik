<script setup lang="ts">
/**
 * The footer of a cursor-paginated list: how many are loaded (and of how many, when the API says) and "Load more".
 *
 *   <UiPagination :loaded="orders.length" :total="total" :has-more="!!cursor" :loading="loadingMore" @load-more="more" />
 *
 * The count is plain text, not a live region (lists refresh on a poll). UiTable renders this for you.
 */
const props = withDefaults(defineProps<{ loaded: number; total?: number | null; hasMore?: boolean; loading?: boolean; moreLabel?: string }>(), {
  total: undefined,
  hasMore: false,
  loading: false,
  moreLabel: undefined,
})
defineEmits<{ 'load-more': [] }>()
const { t, locale } = useI18n()
const summary = computed(() => {
  const n = formatNumber(props.loaded, locale.value)
  return props.total !== null && props.total !== undefined ? t('ui.pagination.loadedOf', { n, total: formatNumber(props.total, locale.value) }) : t('ui.pagination.loaded', { n })
})
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-3">
    <p class="text-caption text-muted tabular-nums">{{ summary }}</p>
    <UiButton v-if="hasMore" size="sm" variant="secondary" :loading="loading" @click="$emit('load-more')">{{ moreLabel ?? t('ui.pagination.more') }}</UiButton>
  </div>
</template>
