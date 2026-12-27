<script setup lang="ts">
/**
 * What is on, above a list. On a phone (`button`): the "Filters" button with its number, a removable chip for every
 * filter that is on, then the daily shortcuts, in one row that scrolls; under it the result's size and "Clear all". Without
 * `button` (the filters are beside the list): the chips and "Clear all", wrapped.
 *
 *   <UiFilterBar button :applied="applied" :shortcuts="quick" :total="t('orders.count', { n })" @open="sheet = true" @remove="remove" @press="press" @clear="clear" />
 *
 * `remove` and `press` carry a chip's id (`filterOf(id)` takes it apart). The default slot goes before the chips (a sort menu).
 */
defineProps<{ applied: AppliedFilter[]; shortcuts?: (AppliedFilter & { count?: number })[]; total?: string; button?: boolean }>()
defineEmits<{ open: []; remove: [id: string]; press: [id: string]; clear: [] }>()
defineSlots<{ default?: () => unknown; note?: () => unknown }>()
const { t, locale } = useI18n()
const scroller = ref<HTMLElement | null>(null)
const { edges } = useOverflowFade(scroller)
</script>

<template>
  <div v-if="button" data-filter-bar>
    <div ref="scroller" class="fade-edges flex items-center gap-2 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" :data-fade-left="edges.left || undefined" :data-fade-right="edges.right || undefined">
      <button type="button" class="relative inline-flex h-9 shrink-0 items-center gap-1.5 rounded-control border border-outline bg-surface px-2.5 text-caption font-medium hit-44 hover:bg-surface-hover focus-visible:-outline-offset-2" aria-haspopup="dialog" data-filters-open @click="$emit('open')">
        <UiIcon name="filter" :size="16" />{{ t('ui.filters.title') }}
        <template v-if="applied.length"><UiBadge tone="indigo" :count="applied.length" aria-hidden="true" /><span class="sr-only">, {{ t('ui.filters.on', { n: formatNumber(applied.length, locale) }) }}</span></template>
      </button>
      <slot />
      <UiFilterChips v-if="applied.length" class="shrink-0" removable :label="t('ui.filters.applied')" :chips="applied" data-applied @remove="$emit('remove', $event)" />
      <UiFilterChips v-if="shortcuts?.length" class="shrink-0" :label="t('ui.filters.shortcuts')" :chips="shortcuts" model-value="" data-shortcuts @update:model-value="$emit('press', String($event))" />
    </div>
    <p v-if="applied.length" class="mt-2 flex min-h-5 items-center gap-3 text-caption">
      <span class="font-medium" role="status" data-filters-total>{{ total }}</span><slot name="note" />
      <button type="button" class="relative ms-auto font-medium text-indigo hit-44 hover:underline" data-clear-filters @click="$emit('clear')">{{ t('ui.filters.clear') }}</button>
    </p>
  </div>
  <div v-else-if="applied.length || $slots.default" class="flex flex-wrap items-center gap-1.5" data-filter-bar>
    <slot />
    <UiFilterChips v-if="applied.length" class="!contents" removable clearable wrap :label="t('ui.filters.applied')" :chips="applied" data-applied @remove="$emit('remove', $event)" @clear="$emit('clear')" />
  </div>
</template>
