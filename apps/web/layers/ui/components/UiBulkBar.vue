<script setup lang="ts">
/**
 * The bar that appears above a table while rows are selected: how many, the actions for them, and a way out.
 * UiTable shows it for you (its `#bulk` slot); use it directly above a list that is not a UiTable.
 *
 *   <UiBulkBar :count="picked.length" :total="total" @clear="picked = []" @select-all="pickAll">
 *     <UiButton size="sm" @click="confirm">{{ t('board.confirmN', { n: picked.length }) }}</UiButton>
 *     <UiButton size="sm" variant="danger-quiet" @click="cancel">{{ t('board.cancel') }}</UiButton>
 *     <template #note>{{ t('board.onlySome') }}</template>
 *   </UiBulkBar>
 *
 * `total` (with `@select-all`) offers "Select all 23". `#note`: one line under the bar when some of the selected
 * rows cannot take the action (say which and why). The count is announced once when it changes (role="status").
 */
defineProps<{ count: number; total?: number | null }>()
defineEmits<{ clear: []; 'select-all': [] }>()
const { t, locale } = useI18n()
</script>

<template>
  <div role="region" :aria-label="t('ui.bulk.label')" class="bg-surface-selected">
    <div class="flex flex-wrap items-center gap-x-2 gap-y-2 px-3 py-2">
      <p class="me-1 font-semibold text-indigo-strong tabular-nums" role="status">{{ t('ui.bulk.selected', { n: formatNumber(count, locale) }, count) }}</p>
      <slot />
      <span class="ms-auto flex items-center gap-3 text-caption">
        <button v-if="total && total > count" type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="$emit('select-all')">{{ t('ui.bulk.selectAll', { n: formatNumber(total, locale) }) }}</button>
        <button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="$emit('clear')">{{ t('ui.bulk.clear') }}</button>
      </span>
    </div>
    <p v-if="$slots.note" class="flex items-start gap-2 border-t border-warning bg-warning-bg px-3 py-1.5 text-caption text-warning"><UiIcon name="info" :size="14" class="mt-0.5" /><span><slot name="note" /></span></p>
  </div>
</template>
