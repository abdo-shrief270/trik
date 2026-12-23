<script setup lang="ts" generic="Row extends object">
import type { RouteLocationRaw } from 'vue-router'

/**
 * UiTable, with the phone rows of the HQ drawings: below 768 px the table has one column, whose cell is the `#phone`
 * slot (an HqRow), in a hairline list instead of a card of labels per row. Everything else (states, selection, paging,
 * the open row) stays the kit table's; every other prop and slot goes straight to it.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps<{
  caption: string
  columns: HqColumn[]
  rows: Row[]
  rowKey?: (keyof Row & string) | ((row: Row) => string)
  rowLabel?: (row: Row) => string
  rowTo?: (row: Row) => RouteLocationRaw | undefined
}>()
const emit = defineEmits<{ 'row-click': [row: Row] }>()
type Cell = (p: { row: Row; value: unknown; index: number }) => unknown
const slots = defineSlots<{ phone(p: { row: Row }): unknown; empty(): unknown; error(): unknown; footer(): unknown; bulk(p: { selected: string[]; clear: () => void }): unknown } & { [name: `cell-${string}`]: Cell }>()
const wide = useMediaQuery(FRAME_QUERY.tablet)
const phone = computed(() => !wide.value)
const shown = computed<HqColumn[]>(() => (phone.value ? [{ id: 'phone', label: props.caption, primary: true }] : props.columns))
const names = computed(() => Object.keys(slots).filter((n) => n !== 'phone') as `cell-${string}`[])
</script>

<template>
  <UiTable
    v-bind="$attrs" :caption="caption" :columns="shown" :rows="rows" :row-key="rowKey" :row-label="rowLabel" :row-to="phone ? undefined : rowTo" stack
    :class="phone ? 'hq-rows' : ''" @row-click="(row) => emit('row-click', row)"
  >
    <template #cell-phone="{ row }"><slot name="phone" :row="row" /></template>
    <template v-for="name in names" :key="name" #[name]="p"><slot :name="name" v-bind="p" /></template>
  </UiTable>
</template>
