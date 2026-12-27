<script setup lang="ts">
/**
 * All of a list's filters on a phone, in one sheet: a box that searches the filters, the fields as chips, and a button
 * that shows the result. The list behind it follows every press.
 *
 *   <UiFilterSheet v-model="open" :fields="fields" :chosen="chosen" :done="t('orders.show', { n })" @press="toggle" @clear="clear">
 *     <template #action><UiButton …>{{ t('x.saveView') }}</UiButton></template>
 *   </UiFilterSheet>
 *
 * `done`: what the button says (with the number, when it is known). The default slot is for filters that aren't a
 * list of values (dates, prices); it hides while the filters are searched. `on`: how many filters are on, when some are not in `chosen`.
 */
const props = defineProps<{ fields: FilterField[]; chosen: Chosen; done: string; on?: number }>()
defineEmits<{ press: [field: string, value: string]; clear: [] }>()
defineSlots<{ option?: (props: { field: FilterField; option: FilterOption }) => unknown; action?: () => unknown; default?: () => unknown }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const find = ref('')
watch(open, (v) => { if (v) find.value = '' })
const shown = computed(() => searchFields(props.fields, find.value))
const many = computed(() => props.fields.reduce((n, f) => n + f.options.length, 0) > 8)
const count = computed(() => props.on ?? appliedFilters(props.fields, props.chosen).length)
</script>

<template>
  <UiSheet v-model="open" :title="t('ui.filters.title')">
    <template #header>
      <span class="flex min-w-0 flex-1 items-center justify-between gap-2"><strong class="text-title font-semibold">{{ t('ui.filters.title') }}</strong><slot name="action" /></span>
    </template>
    <UiSearchField v-if="many" v-model="find" :label="t('ui.filters.find')" :placeholder="t('ui.filters.find')" />
    <UiFilterGroup v-for="f in shown" :key="f.id" look="chips" :limit="find.trim() ? 40 : 8" :field="find.trim() ? { ...f, limit: undefined } : f" :chosen="chosen[f.id]" @press="$emit('press', f.id, $event)">
      <template #option="{ option }"><slot name="option" :field="f" :option="option" /></template>
    </UiFilterGroup>
    <p v-if="find.trim() && !shown.length" class="mt-4 text-muted" role="status">{{ t('ui.filters.findNone') }}</p>
    <div v-show="!find.trim()"><slot /></div>
    <template #footer>
      <UiButton variant="ghost" :disabled="!count" data-clear-filters @click="$emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
      <UiButton class="flex-1" data-filters-done @click="open = false">{{ done }}</UiButton>
    </template>
  </UiSheet>
</template>
