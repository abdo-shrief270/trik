<script lang="ts">
import type { RouteLocationRaw } from 'vue-router'

export interface TableColumn {
  id: string
  /** The header text (and, in stack mode, the label beside each value). */
  label: string
  /** Numbers: aligned to the reading end with tabular digits. */
  numeric?: boolean
  align?: 'start' | 'end' | 'center'
  /** Keep the header for screen readers only (an actions column). */
  hideLabel?: boolean
  /** Stack mode: this cell is the card's title row (no label). Usually the first column. */
  primary?: boolean
  /** Stack mode: leave this column out of the card. */
  stackHidden?: boolean
  /** Extra classes for the column's cells (a width, `whitespace-nowrap`…). */
  class?: string
}
</script>

<script setup lang="ts" generic="Row extends object">
/**
 * The data table: one look for every list (padding, header, hover, numbers), with the states built in.
 *
 *   <UiTable
 *     :caption="t('orders.all')" :columns="columns" :rows="orders" row-key="id" stack
 *     :loading="loading" :error="!!error" :row-to="(o) => `/orders/${o.id}`"
 *     :loaded="orders.length" :has-more="!!cursor" :loading-more="loadingMore" @load-more="more"
 *   >
 *     <template #cell-number="{ row }"><span dir="ltr">#{{ orderNo(row.number) }}</span></template>
 *     <template #cell-total="{ row }">{{ formatMoney(row.total, locale) }}</template>
 *     <template #empty><UiEmptyState variant="filtered" :title="t('orders.none')" compact /></template>
 *     <template #error><UiErrorState compact :message="…" @retry="load" /></template>
 *   </UiTable>
 *
 * - Cells: `#cell-<column id>` (`{ row, value, index }`); without a slot the row's own `row[column.id]` is printed.
 *   Headers: `#head-<column id>` (e.g. to add a UiHelp).
 * - `stack`: below `md` every row becomes a card (the `primary` column is its title, the others "label: value"
 *   lines), so nothing scrolls sideways on a phone. Without it the table scrolls inside its card.
 * - `selectable` + `v-model:selected` (row keys): a checkbox column with "select all" (dash when partly selected).
 *   `row-label` names each row for screen readers.
 * - `row-to`: the row opens a page. The `primary` cell holds the real link (keyboard, screen readers, middle-click);
 *   a click elsewhere in the row follows it too. Buttons, links and checkboxes inside the row keep working.
 * - States: `loading` with no rows shows skeleton rows; `error` shows the `#error` slot; no rows shows `#empty`.
 * - Footer: with `loaded` it shows the count and, with `has-more`, "Load more" (UiPagination). `#footer` replaces it.
 * - `sticky`: the header stays put while the body scrolls inside the table (give `max-height`, or let the parent
 *   bound the height).
 */
const props = withDefaults(
  defineProps<{
    columns: TableColumn[]
    rows: Row[]
    /** The table's name for screen readers (visually hidden). */
    caption: string
    rowKey?: (keyof Row & string) | ((row: Row) => string)
    density?: 'comfortable' | 'compact'
    stack?: boolean
    sticky?: boolean
    maxHeight?: string
    loading?: boolean
    skeletonRows?: number
    error?: boolean
    selectable?: boolean
    rowLabel?: (row: Row) => string
    rowTo?: (row: Row) => RouteLocationRaw | undefined
    clickable?: boolean
    loaded?: number
    total?: number | null
    hasMore?: boolean
    loadingMore?: boolean
  }>(),
  {
    rowKey: undefined, density: 'comfortable', stack: false, sticky: false, maxHeight: undefined, loading: false, skeletonRows: 5, error: false,
    selectable: false, rowLabel: undefined, rowTo: undefined, clickable: false, loaded: undefined, total: undefined, hasMore: false, loadingMore: false,
  },
)
const emit = defineEmits<{ 'load-more': []; 'row-click': [row: Row] }>()
const selected = defineModel<string[]>('selected', { default: () => [] })
defineSlots<
  { [K in `cell-${string}`]?: (props: { row: Row; value: unknown; index: number }) => unknown }
  & { [K in `head-${string}`]?: (props: { column: TableColumn }) => unknown }
  & { empty?: () => unknown; error?: () => unknown; footer?: () => unknown }
>()
const { t } = useI18n()

const keyOf = (row: Row, index: number): string => {
  const k = props.rowKey
  if (typeof k === 'function') return k(row)
  const v = (row as Record<string, unknown>)[k ?? 'id']
  return v === undefined || v === null ? String(index) : String(v)
}
const valueOf = (row: Row, column: TableColumn): unknown => (row as Record<string, unknown>)[column.id]
const text = (v: unknown): string => (v === null || v === undefined || v === '' ? '—' : String(v))

const ids = computed(() => props.rows.map(keyOf))
const state = computed(() => selectionState(selected.value, ids.value))
const labelOf = (row: Row, index: number) => t('ui.table.selectRow', { label: props.rowLabel?.(row) ?? String(index + 1) })

const showSkeleton = computed(() => props.loading && props.rows.length === 0 && !props.error)
const showEmpty = computed(() => !props.loading && !props.error && props.rows.length === 0)
const showTable = computed(() => !props.error && !showEmpty.value)
const interactive = computed(() => props.clickable || !!props.rowTo)

/** A click on the row itself (not on a control inside it) opens it. */
function onRowClick(e: MouseEvent, row: Row) {
  if ((e.target as HTMLElement).closest('a, button, input, label, select, textarea, [role="button"], [role="menuitem"]')) return
  if (window.getSelection()?.toString()) return // the user is selecting text
  emit('row-click', row)
  const to = props.rowTo?.(row)
  if (to) navigateTo(to)
}

const pad = computed(() => (props.density === 'compact' ? 'px-3 py-2' : 'px-3 py-3'))
const align = (c: TableColumn) => ({ start: 'text-start', end: 'text-end', center: 'text-center' })[c.align ?? (c.numeric ? 'end' : 'start')]
// stack mode: the table's boxes become blocks below md (roles keep the table semantics for screen readers)
const S = computed(() => ({
  block: props.stack ? 'max-md:block' : '',
  head: props.stack ? 'max-md:sr-only' : '',
  row: props.stack ? 'max-md:mb-3 max-md:block max-md:rounded-card max-md:border max-md:border-line max-md:bg-surface max-md:p-4 max-md:last:mb-0' : '',
  cell: props.stack ? 'max-md:flex max-md:items-start max-md:justify-between max-md:gap-4 max-md:px-0 max-md:py-1.5 max-md:text-start max-md:before:shrink-0 max-md:before:text-caption max-md:before:text-muted max-md:before:content-[attr(data-label)]' : '',
  primary: props.stack ? 'max-md:block max-md:px-0 max-md:pt-0 max-md:pb-2 max-md:text-start max-md:font-semibold' : '',
  select: props.stack ? 'max-md:float-end max-md:block max-md:w-auto max-md:p-0' : '',
}))
</script>

<template>
  <div class="overflow-hidden rounded-card border border-line bg-surface" :class="stack && showTable ? 'max-md:overflow-visible max-md:rounded-none max-md:border-0 max-md:bg-transparent' : ''">
    <div v-if="showTable" class="overflow-x-auto" :class="[sticky ? 'overflow-y-auto' : '', stack ? 'max-md:overflow-visible' : '']" :style="sticky ? { maxHeight: maxHeight ?? '100%' } : undefined">
      <table role="table" class="w-full border-collapse text-body" :class="S.block" :aria-busy="loading || undefined">
        <caption class="sr-only">{{ caption }}</caption>
        <thead role="rowgroup" :class="S.head">
          <tr role="row">
            <th v-if="selectable" role="columnheader" scope="col" class="w-12 border-b border-line bg-surface py-2.5 ps-5 pe-1 text-start" :class="sticky ? 'sticky top-0 z-sticky' : ''">
              <UiCheckbox
                :model-value="state === 'all'"
                :indeterminate="state === 'some'"
                :label="t('ui.table.selectAll')"
                hide-label
                :disabled="rows.length === 0"
                @update:model-value="selected = toggleAll(selected, ids)"
              />
            </th>
            <th
              v-for="(c, n) in columns"
              :key="c.id"
              role="columnheader"
              scope="col"
              class="border-b border-line bg-surface py-2.5 text-caption font-semibold whitespace-nowrap text-muted"
              :class="[align(c), n === 0 && !selectable ? 'ps-5 pe-3' : n === columns.length - 1 ? 'ps-3 pe-5' : 'px-3', sticky ? 'sticky top-0 z-sticky' : '']"
            >
              <span :class="{ 'sr-only': c.hideLabel }"><slot :name="`head-${c.id}`" :column="c">{{ c.label }}</slot></span>
            </th>
          </tr>
        </thead>
        <tbody role="rowgroup" :class="S.block">
          <template v-if="showSkeleton">
            <tr v-for="r in skeletonRows" :key="r" role="row" class="border-b border-line last:border-0" :class="S.row">
              <td v-if="selectable" role="cell" class="py-3 ps-5 pe-1" :class="S.select"><UiSkeleton class="size-5" /></td>
              <td v-for="(c, n) in columns" :key="c.id" role="cell" :class="[pad, n === 0 && !selectable ? 'ps-5' : '', n === columns.length - 1 ? 'pe-5' : '', c.stackHidden && stack ? 'max-md:hidden' : '', c.primary ? S.primary : stack ? 'max-md:block max-md:px-0 max-md:py-1.5' : '']">
                <UiSkeleton class="h-4" :class="c.primary ? 'w-40 max-w-full' : n % 2 ? 'w-24' : 'w-16'" />
              </td>
            </tr>
          </template>
          <tr
            v-for="(row, i) in showSkeleton ? [] : rows"
            :key="keyOf(row, i)"
            role="row"
            class="border-b border-line transition-colors duration-fast last:border-0"
            :class="[S.row, interactive ? 'cursor-pointer hover:bg-paper' : '', selected.includes(keyOf(row, i)) ? 'bg-indigo-soft/50' : '']"
            @click="onRowClick($event, row)"
          >
            <td v-if="selectable" role="cell" class="w-12 py-3 ps-5 pe-1 align-middle" :class="S.select">
              <UiCheckbox :model-value="selected.includes(keyOf(row, i))" :label="labelOf(row, i)" hide-label @update:model-value="selected = toggleOne(selected, keyOf(row, i))" />
            </td>
            <td
              v-for="(c, n) in columns"
              :key="c.id"
              role="cell"
              class="align-middle"
              :class="[pad, align(c), c.numeric ? 'tabular-nums' : '', n === 0 && !selectable ? 'ps-5' : '', n === columns.length - 1 ? 'pe-5' : '', c.class, c.stackHidden && stack ? 'max-md:hidden' : '', c.primary ? S.primary : S.cell]"
              :data-label="c.primary || c.hideLabel ? undefined : c.label"
            >
              <NuxtLink v-if="c.primary && rowTo?.(row)" :to="rowTo(row)!" class="relative rounded-sm font-semibold text-indigo hit-44 hover:underline" :class="stack ? 'max-md:inline-flex max-md:min-h-11 max-md:items-center' : ''">
                <slot :name="`cell-${c.id}`" :row="row" :value="valueOf(row, c)" :index="i">{{ text(valueOf(row, c)) }}</slot>
              </NuxtLink>
              <span v-else :class="stack && !c.primary ? 'contents max-md:block max-md:min-w-0 max-md:text-end' : 'contents'">
                <slot :name="`cell-${c.id}`" :row="row" :value="valueOf(row, c)" :index="i">{{ text(valueOf(row, c)) }}</slot>
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <slot v-else-if="error" name="error" />
    <slot v-else name="empty" />
    <div
      v-if="showTable && !showSkeleton && ($slots.footer || loaded !== undefined || hasMore)"
      class="border-t border-line px-5 py-3"
      :class="stack ? 'max-md:border-0 max-md:px-0' : ''"
    >
      <slot name="footer">
        <UiPagination :loaded="loaded ?? rows.length" :total="total" :has-more="hasMore" :loading="loadingMore" @load-more="emit('load-more')" />
      </slot>
    </div>
  </div>
</template>
