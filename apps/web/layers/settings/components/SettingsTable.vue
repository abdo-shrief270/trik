<script setup lang="ts" generic="Row extends object">
import type { RouteLocationRaw } from 'vue-router'
import { isStacked } from '../../ui/utils/kit'
import { phoneCells, type SettingsColumn } from '../utils/phoneTable'

/**
 * A settings list: a UiTable where there is room, and on a phone the compact row of the drawings (Ph Set…): the name
 * with its chip, one line of text, then the switch, the button, the "⋯" menu or a chevron. UiTable's own `stack` gives a
 * labelled line per column, four or more per row: too long for a list of ten.
 *
 *   <SettingsTable :caption="…" :columns="columns" :rows="rows" clickable :current="open?.id" @row-click="open($event)">
 *     <template #cell-name="{ row }">…</template>
 *     <template #phone-actions="{ row }"><RowMenu …/></template>
 *   </SettingsTable>
 *
 * - Columns are UiTable's, with `phone` for the cell's place in the compact row (`SettingsColumn`). The same `#cell-<id>`
 *   slot draws it in both; `#phone-<id>` replaces it in the compact row.
 * - `stack-below`: compact when the list itself is narrower than this many px (default: when the window is below `md`).
 * - It sits in a SettingsCard, without a border of its own; `card` is for a list that stands on the page.
 * - `#empty`, `#error`, `loaded`, `has-more`, `row-to` and the rest are UiTable's.
 */
const props = withDefaults(defineProps<{
  columns: SettingsColumn<Row>[]
  rows: Row[]
  caption: string
  rowKey?: (keyof Row & string) | ((row: Row) => string)
  stackBelow?: number
  card?: boolean
  loading?: boolean
  skeletonRows?: number
  error?: boolean
  rowLabel?: (row: Row) => string
  rowTo?: (row: Row) => RouteLocationRaw | undefined
  clickable?: boolean
  loaded?: number
  hasMore?: boolean
  loadingMore?: boolean
  current?: string | null
}>(), {
  rowKey: undefined, stackBelow: undefined, card: false, loading: false, skeletonRows: 3, error: false, rowLabel: undefined, rowTo: undefined, clickable: false,
  loaded: undefined, hasMore: false, loadingMore: false, current: undefined,
})
const emit = defineEmits<{ 'load-more': []; 'row-click': [row: Row] }>()
type Cell = (props: { row: Row; value?: unknown; index: number }) => unknown
defineSlots<{ [K in `cell-${string}` | `phone-${string}`]?: Cell } & { empty?: () => unknown; error?: () => unknown }>()

const tablet = useMediaQuery(FRAME_QUERY.tablet)
const root = ref<HTMLElement | null>(null)
const width = ref<number | null>(null)
let observer: ResizeObserver | undefined
onMounted(() => {
  if (props.stackBelow === undefined || !root.value || typeof ResizeObserver !== 'function') return
  width.value = root.value.getBoundingClientRect().width
  observer = new ResizeObserver((entries) => (width.value = entries[0]?.contentRect.width ?? width.value))
  observer.observe(root.value)
})
onBeforeUnmount(() => observer?.disconnect())
const compact = computed(() => isStacked(props.stackBelow, width.value, !tablet.value))

const keyOf = (row: Row, index: number): string => {
  const v = typeof props.rowKey === 'function' ? props.rowKey(row) : (row as Record<string, unknown>)[props.rowKey ?? 'id']
  return v === undefined || v === null ? String(index) : String(v)
}
const list = computed(() => props.rows.map((row, index) => ({ row, index, key: keyOf(row, index), cells: phoneCells(props.columns, row) })))
const text = (row: Row, id: string): string => { const v = (row as Record<string, unknown>)[id]; return v === null || v === undefined || v === '' ? '—' : String(v) }

/** A tap on the row itself (not on a control inside it) opens it. The name holds the real button or link. */
function onRow(e: MouseEvent, row: Row) {
  if ((e.target as HTMLElement).closest('a, button, input, label, select, textarea')) return
  if (window.getSelection()?.toString()) return
  emit('row-click', row)
  const to = props.rowTo?.(row)
  if (to) void navigateTo(to)
}
</script>

<template>
  <div ref="root" class="min-w-0">
    <UiTable
      v-if="!compact" :class="card ? '' : 'border-0'" :columns="columns" :rows="rows" :caption="caption" :row-key="rowKey" :loading="loading" :skeleton-rows="skeletonRows" :error="error" :row-label="rowLabel" :row-to="rowTo"
      :clickable="clickable" :loaded="loaded" :has-more="hasMore" :loading-more="loadingMore" :current="current" @load-more="emit('load-more')" @row-click="emit('row-click', $event)"
    >
      <template v-for="c in columns" :key="c.id" #[`cell-${c.id}`]="{ row, value, index }"><slot :name="`cell-${c.id}`" :row="row" :value="value" :index="index">{{ text(row, c.id) }}</slot></template>
      <template v-if="$slots.empty" #empty><slot name="empty" /></template>
      <template v-if="$slots.error" #error><slot name="error" /></template>
    </UiTable>
    <div v-else :class="card ? 'overflow-hidden rounded-card border border-line bg-surface' : ''" data-compact>
      <slot v-if="error" name="error" />
      <div v-else-if="loading && !rows.length" class="px-4 py-3" aria-busy="true"><UiSkeletonRows shape="lines" :rows="skeletonRows" /></div>
      <slot v-else-if="!rows.length" name="empty" />
      <ul v-else class="divide-y divide-line-soft" :aria-label="caption" :aria-busy="loading || undefined">
        <li
          v-for="{ row, index, key, cells } in list" :key="key" class="relative flex items-start gap-3 px-4 py-3" :data-row-key="key" :aria-current="current === key ? 'true' : undefined"
          :class="[current === key ? 'bg-surface-selected' : '', clickable || rowTo ? 'cursor-pointer active:bg-surface-hover' : '']" @click="onRow($event, row)"
        >
          <span v-if="current === key" class="absolute inset-y-0 start-0 w-[3px] bg-indigo" aria-hidden="true" />
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-start gap-x-2 gap-y-1">
              <div v-for="c in cells.title" :key="c.id" class="max-w-full min-w-0 font-medium">
                <NuxtLink v-if="rowTo?.(row)" :to="rowTo(row)!" class="relative hit-44"><slot :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot></NuxtLink>
                <slot v-else :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot>
              </div>
              <span v-for="c in cells.chip" :key="c.id" class="inline-flex max-w-full shrink-0 items-center gap-1"><slot :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot></span>
            </div>
            <p v-if="cells.line.length" class="mt-0.5 text-caption break-words text-muted [&_.block]:inline [&_.block]:before:content-['_·_']">
              <template v-for="(c, i) in cells.line" :key="c.id"><template v-if="i"> · </template><template v-if="c.phoneLabel">{{ `${c.label} ` }}</template><span><slot :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot></span></template>
            </p>
            <div v-for="c in cells.block" :key="c.id" class="mt-1 text-caption text-muted"><template v-if="c.phoneLabel">{{ `${c.label} ` }}</template><slot :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot></div>
            <dl v-if="cells.grid.length" :class="cells.grid.length === 4 || cells.grid.length > 6 ? 'grid-cols-4' : 'grid-cols-3'" class="mt-2 grid items-end gap-x-3 gap-y-2 text-caption">
              <div v-for="c in cells.grid" :key="c.id" class="min-w-0"><dt class="text-muted">{{ c.label }}</dt><dd class="font-medium break-words tabular-nums"><slot :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot></dd></div>
            </dl>
            <div v-if="cells.foot.length" class="mt-1.5 flex flex-wrap items-center gap-1.5 text-caption"><template v-for="c in cells.foot" :key="c.id"><slot :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot></template></div>
          </div>
          <div v-if="cells.end.length || clickable" class="flex shrink-0 items-center gap-2 pt-px">
            <template v-for="c in cells.end" :key="c.id"><slot :name="`phone-${c.id}`" :row="row" :index="index"><slot :name="`cell-${c.id}`" :row="row" :index="index">{{ text(row, c.id) }}</slot></slot></template>
            <UiIcon v-if="clickable" name="chevronRight" :size="16" class="text-muted" />
          </div>
        </li>
      </ul>
      <div v-if="rows.length && !error && (loaded !== undefined || hasMore)" class="border-t border-line px-4 py-2.5"><UiPagination :loaded="loaded ?? rows.length" :has-more="hasMore" :loading="loadingMore" @load-more="emit('load-more')" /></div>
    </div>
  </div>
</template>
