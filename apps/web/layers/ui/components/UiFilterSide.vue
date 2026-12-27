<script setup lang="ts">
/**
 * The filters in a list's side panel, under its single choice (UiSideGroup): "Filters, they add up", "Clear all" while
 * any is on, then a UiFilterGroup for each field.
 *
 *   <UiFilterSide :fields="fields" :chosen="chosen" @press="toggle" @clear="clear">
 *     <template #option="{ field, option }">…</template>
 *   </UiFilterSide>
 *
 * The default slot is for what isn't a list of values (a range of prices). `on`: how many filters are on, when some
 * are not in `chosen`.
 */
const props = defineProps<{ fields: FilterField[]; chosen: Chosen; on?: number }>()
defineEmits<{ press: [field: string, value: string]; clear: [] }>()
defineSlots<{ option?: (props: { field: FilterField; option: FilterOption }) => unknown; default?: () => unknown }>()
const { t } = useI18n()
const id = useId()
const count = computed(() => props.on ?? appliedFilters(props.fields, props.chosen).length)
</script>

<template>
  <section class="mt-4 border-t border-line pt-2" :aria-labelledby="id" data-filters-side>
    <div class="flex min-h-7 items-center justify-between gap-2 px-2">
      <h2 :id="id" class="truncate font-semibold">{{ t('ui.filters.title') }} <span class="text-caption font-normal text-muted">{{ t('ui.filters.addUp') }}</span></h2>
      <button v-if="count" type="button" class="relative shrink-0 text-caption font-medium text-indigo hit-44 hover:underline" data-clear-filters @click="$emit('clear')">{{ t('ui.filters.clear') }}</button>
    </div>
    <UiFilterGroup v-for="f in fields" :key="f.id" class="first-of-type:mt-1.5" :field="f" :chosen="chosen[f.id]" @press="$emit('press', f.id, $event)">
      <template #option="{ option }"><slot name="option" :field="f" :option="option" /></template>
    </UiFilterGroup>
    <slot />
  </section>
</template>
