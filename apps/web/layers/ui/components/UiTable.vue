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
 *   `:stack-below="900"` stacks by the table's own width instead (in px): use it where the space beside a rail or a
 *   filter column, not the window, decides whether the columns fit. In cell slots and column classes, style the two
 *   layouts with the `stacked:` and `unstacked:` variants (they follow either rule); the root has `data-stacked`.
 * - `selectable` + `v-model:selected` (row keys): a checkbox column with "select all" (dash when partly selected).
 *   `row-label` names each row for screen readers. While rows are selected the `#bulk` slot (`{ selected, clear }`)
 *   shows above the table inside a UiBulkBar: put the actions there. A selected row is tinted, with a 3 px indigo
 *   edge at its start. `current` (a row key) marks the row whose details are open in the end panel the same way.
 * - `row-to`: the row opens a page. The `primary` cell holds the real link (keyboard, screen readers, middle-click);
 *   a click elsewhere in the row follows it too. Buttons, links and checkboxes inside the row keep working.
 * - States: `loading` with no rows shows skeleton rows; `error` shows the `#error` slot; no rows shows `#empty`.
 * - Total row: `#total-<column id>` slots print a last row of sums under the rows (`total-label` names it, in the first column).
 *   Stacked, it is a card of its own. Only sums of everything the list holds belong there, never of the loaded page.
 * - Footer: with `loaded` it shows the count and, with `has-more`, "Load more" (UiPagination). `#footer` replaces it.
 * - `sticky`: the header stays put while the body scrolls inside the table (give `max-height`, or put the table in
 *   a flex column of fixed height: it fills what is left). Stacked cards scroll with the page instead.
 * - Each row carries `data-row-key` (its key), for a page that moves focus between rows (keyboard shortcuts).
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
    /** With `stack`: stack when the table itself is narrower than this many px (default: when the window is below `md`). */
    stackBelow?: number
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
    /** The key of the row that is open beside the table (the end panel): tinted like a selected row. */
    current?: string | null
    /** The first cell of the total row (`#total-<id>` slots): "Total". */
    totalLabel?: string
  }>(),
  {
    rowKey: undefined, density: 'comfortable', stack: false, stackBelow: undefined, sticky: false, maxHeight: undefined, loading: false, skeletonRows: 5, error: false,
    selectable: false, rowLabel: undefined, rowTo: undefined, clickable: false, loaded: undefined, total: undefined, hasMore: false, loadingMore: false, current: undefined, totalLabel: undefined,
  },
)
const emit = defineEmits<{ 'load-more': []; 'row-click': [row: Row] }>()
const selected = defineModel<string[]>('selected', { default: () => [] })
defineSlots<
  { [K in `cell-${string}`]?: (props: { row: Row; value: unknown; index: number }) => unknown }
  & { [K in `head-${string}`]?: (props: { column: TableColumn }) => unknown }
  & { [K in `total-${string}`]?: (props: { column: TableColumn }) => unknown }
  & { empty?: () => unknown; error?: () => unknown; footer?: () => unknown; bulk?: (props: { selected: string[]; clear: () => void }) => unknown }
>()
const { t } = useI18n()
const slots = useSlots()
/** The columns that have a sum. Read at each render: slots are not reactive. */
const hasTotals = () => props.columns.some((c) => !!slots[`total-${c.id}`])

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

// Stack mode: are the rows cards right now? By the window (below `md`), or with `stackBelow` by the table's own width.
// The app renders in the browser only, and the width is measured before the first paint, so there is no flash.
const root = ref<HTMLElement | null>(null)
const wide = import.meta.client && typeof window.matchMedia === 'function' ? window.matchMedia('(min-width: 48rem)') : null
const narrowWindow = ref(wide ? !wide.matches : false)
const width = ref<number | null>(null)
let observer: ResizeObserver | undefined
const onWindow = (e: MediaQueryListEvent) => (narrowWindow.value = !e.matches)
onMounted(() => {
  wide?.addEventListener('change', onWindow)
  if (!props.stack || props.stackBelow === undefined || !root.value || typeof ResizeObserver !== 'function') return
  width.value = root.value.getBoundingClientRect().width
  observer = new ResizeObserver((entries) => (width.value = entries[0]?.contentRect.width ?? width.value))
  observer.observe(root.value)
})
onBeforeUnmount(() => {
  wide?.removeEventListener('change', onWindow)
  observer?.disconnect()
})
const stacked = computed(() => props.stack && isStacked(props.stackBelow, width.value, narrowWindow.value))

const pad = computed(() => (props.density === 'compact' ? 'px-3 py-1.5' : 'px-3 py-2.5'))
const align = (c: TableColumn) => ({ start: 'text-start', end: 'text-end', center: 'text-center' })[c.align ?? (c.numeric ? 'end' : 'start')]
// the 3 px indigo edge of a selected or open row sits on its first cell
const EDGE = 'relative before:absolute before:inset-y-0 before:start-0 before:w-[3px] before:bg-indigo'
const edge = (n: number) => [n === 0 && !props.selectable ? 'ps-4' : '', n === props.columns.length - 1 ? 'pe-4' : '']
// Stacked, the table's boxes become blocks (roles keep the table semantics for screen readers). The two layouts
// never share a cell's spacing classes: one set or the other, so no rule has to win over another.
const CARD = 'mb-2 block rounded-card border px-3.5 py-3 last:mb-0'
const LINE = 'flex items-start justify-between gap-4 py-1 text-start before:shrink-0 before:text-caption before:text-muted before:content-[attr(data-label)]'
const TITLE = 'block pb-1.5 text-start font-semibold'
const rowClass = (chosen: boolean) =>
  stacked.value
    ? [CARD, chosen ? 'border-indigo bg-indigo-soft' : 'border-line bg-surface']
    : ['border-b border-line-soft last:border-0', interactive.value ? 'cursor-pointer' : '', chosen ? 'bg-surface-selected' : interactive.value ? 'hover:bg-surface-hover focus-within:bg-surface-hover' : '']
const cellClass = (c: TableColumn, n: number) =>
  stacked.value
    ? [c.numeric ? 'tabular-nums' : '', c.class, c.stackHidden ? 'hidden' : '', c.primary ? TITLE : LINE]
    : ['align-middle', pad.value, align(c), c.numeric ? 'tabular-nums' : '', ...edge(n), c.class]
</script>

<template>
  <div
    ref="root"
    :data-stacked="stacked || undefined"
    :data-unstacked="!stacked || undefined"
    :class="[stacked && showTable ? '' : 'overflow-hidden rounded-card border border-line bg-surface', sticky && !stacked ? 'flex min-h-0 flex-col' : '']"
  >
    <UiBulkBar v-if="selectable && selected.length && $slots.bulk && showTable" :count="selected.length" :class="stacked ? 'mb-2 rounded-card border border-line' : 'border-b border-line'" @clear="selected = []">
      <slot name="bulk" :selected="selected" :clear="() => (selected = [])" />
    </UiBulkBar>
    <div v-if="showTable" :class="stacked ? '' : ['overflow-x-auto', sticky ? 'min-h-0 overflow-y-auto' : '']" :style="sticky && !stacked ? { maxHeight: maxHeight ?? '100%' } : undefined">
      <table role="table" class="w-full border-collapse text-body" :class="stacked ? 'block' : ''" :aria-busy="loading || undefined">
        <caption class="sr-only">{{ caption }}</caption>
        <thead role="rowgroup" :class="stacked ? 'sr-only' : ''">
          <tr role="row">
            <th v-if="selectable" role="columnheader" scope="col" class="w-10 border-b border-line bg-surface-page py-2 ps-3 pe-1 text-start" :class="sticky ? 'sticky top-0 z-sticky' : ''">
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
              class="border-b border-line bg-surface-page py-2 text-caption font-medium whitespace-nowrap text-muted"
              :class="[align(c), n === 0 && !selectable ? 'ps-4 pe-3' : n === columns.length - 1 ? 'ps-3 pe-4' : 'px-3', sticky ? 'sticky top-0 z-sticky' : '']"
            >
              <span :class="c.hideLabel ? 'sr-only' : 'inline-flex items-center gap-1'"><slot :name="`head-${c.id}`" :column="c">{{ c.label }}</slot></span>
            </th>
          </tr>
        </thead>
        <tbody role="rowgroup" :class="stacked ? 'block' : ''">
          <template v-if="showSkeleton">
            <tr v-for="r in skeletonRows" :key="r" role="row" :class="stacked ? [CARD, 'border-line bg-surface'] : 'border-b border-line-soft last:border-0'">
              <td v-if="selectable" role="cell" :class="stacked ? 'float-end block' : 'py-2.5 ps-3 pe-1'"><UiSkeleton class="size-4" /></td>
              <td v-for="(c, n) in columns" :key="c.id" role="cell" :class="stacked ? [c.stackHidden ? 'hidden' : 'block', c.primary ? 'pb-2' : 'py-1.5'] : [pad, ...edge(n)]">
                <UiSkeleton class="my-[2.5px] h-4" :class="c.primary ? 'w-40 max-w-full' : n % 2 ? 'w-24' : 'w-16'" />
              </td>
            </tr>
          </template>
          <tr
            v-for="(row, i) in showSkeleton ? [] : rows"
            :key="keyOf(row, i)"
            role="row"
            class="transition-colors duration-fast"
            :class="rowClass(selected.includes(keyOf(row, i)) || current === keyOf(row, i))"
            :aria-current="current === keyOf(row, i) ? 'true' : undefined"
            :data-row-key="keyOf(row, i)"
            @click="onRowClick($event, row)"
          >
            <td v-if="selectable" role="cell" :class="stacked ? 'float-end block' : ['w-10 py-2.5 ps-3 pe-1 align-middle', selected.includes(keyOf(row, i)) || current === keyOf(row, i) ? EDGE : '']">
              <UiCheckbox :model-value="selected.includes(keyOf(row, i))" :label="labelOf(row, i)" hide-label @update:model-value="selected = toggleOne(selected, keyOf(row, i))" />
            </td>
            <td v-for="(c, n) in columns" :key="c.id" role="cell" :class="[cellClass(c, n), !stacked && n === 0 && !selectable && (selected.includes(keyOf(row, i)) || current === keyOf(row, i)) ? EDGE : '']" :data-label="c.primary || c.hideLabel ? undefined : c.label">
              <NuxtLink v-if="c.primary && rowTo?.(row)" :to="rowTo(row)!" class="relative rounded-chip font-semibold text-indigo hit-44 hover:underline" :class="stacked ? 'inline-flex min-h-11 items-center' : ''">
                <slot :name="`cell-${c.id}`" :row="row" :value="valueOf(row, c)" :index="i">{{ text(valueOf(row, c)) }}</slot>
              </NuxtLink>
              <span v-else :class="stacked && !c.primary ? 'block min-w-0 text-end' : 'contents'">
                <slot :name="`cell-${c.id}`" :row="row" :value="valueOf(row, c)" :index="i">{{ text(valueOf(row, c)) }}</slot>
              </span>
            </td>
          </tr>
        </tbody>
        <tfoot v-if="hasTotals() && rows.length && !showSkeleton" role="rowgroup" :class="stacked ? 'block' : ''" data-total>
          <tr role="row" :class="stacked ? [CARD, 'mt-2 border-line bg-surface-page'] : 'border-t border-line bg-surface-page font-semibold'">
            <td v-if="selectable && !stacked" role="cell" />
            <template v-for="(c, n) in columns" :key="c.id">
              <component
                :is="n === 0 ? 'th' : 'td'"
                v-if="!stacked || n === 0 || $slots[`total-${c.id}`]"
                :role="n === 0 ? 'rowheader' : 'cell'"
                :scope="n === 0 ? 'row' : undefined"
                :class="stacked ? (n === 0 ? TITLE : [LINE, c.numeric ? 'tabular-nums' : '']) : [pad, 'align-middle', n === 0 ? 'text-start' : align(c), c.numeric ? 'tabular-nums' : '', ...edge(n)]"
                :data-label="n === 0 || c.hideLabel ? undefined : c.label"
              >
                <template v-if="n === 0">{{ totalLabel ?? t('ui.table.total') }}</template><slot :name="`total-${c.id}`" :column="c" />
              </component>
            </template>
          </tr>
        </tfoot>
      </table>
    </div>
    <slot v-else-if="error" name="error" />
    <slot v-else name="empty" />
    <div v-if="showTable && !showSkeleton && ($slots.footer || loaded !== undefined || hasMore)" :class="stacked ? 'py-2.5' : 'border-t border-line px-4 py-2.5'">
      <slot name="footer">
        <UiPagination :loaded="loaded ?? rows.length" :total="total" :has-more="hasMore" :loading="loadingMore" @load-more="emit('load-more')" />
      </slot>
    </div>
  </div>
</template>
