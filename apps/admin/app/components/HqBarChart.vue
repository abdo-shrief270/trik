<script lang="ts">
export interface ChartSeries {
  id: string
  label: string
  /** a token background class for the mark and its legend swatch (`bg-indigo`) */
  color: string
}
export interface ChartPoint {
  /** the day, `YYYY-MM-DD` */
  day: string
  /** one value per series id */
  values: Record<string, number>
}
</script>

<script setup lang="ts">
/**
 * A small daily bar chart for the overview (kit candidate: UiBarChart). One series, or a few stacked.
 *
 * - A visible scale: gridlines a round step apart with their values (0, 5, 10 … a round top), and the first, middle
 *   and last day.
 * - Per-bar values: hover a bar, or focus the chart and use the arrow keys (Home / End jump); the readout under the
 *   plot names the day and every series' value. It is plain text, not a live region (the bars carry their own names).
 * - A legend when there is more than one series, so colour is never the only key; segments keep a 2 px gap.
 * - A text alternative: "Show as a table" opens the same numbers as a real table.
 *
 *   <HqBarChart :title="t('states.overview.ordersSeries')" :series="[{ id: 'count', label: t('states.overview.ordersSeries'), color: 'bg-indigo' }]" :points="points" />
 */
const props = defineProps<{ title: string; series: ChartSeries[]; points: ChartPoint[]; emptyText: string }>()
const { t, locale } = useI18n()
const uid = useId()

const totalOf = (p: ChartPoint) => props.series.reduce((s, x) => s + (p.values[x.id] ?? 0), 0)
const scale = computed(() => chartScale(Math.max(0, ...props.points.map(totalOf))))
const empty = computed(() => props.points.every((p) => totalOf(p) === 0))
const num = (n: number) => formatNumber(n, locale.value)
const day = (d: string, style: 'short' | 'medium' = 'short') => formatDate(`${d}T12:00:00Z`, locale.value, style, 'UTC')
const axisDays = computed(() => {
  const p = props.points
  if (!p.length) return []
  return [...new Set([0, Math.floor((p.length - 1) / 2), p.length - 1])].map((i) => p[i]!.day)
})

const active = ref<number | null>(null)
const stop = ref(0) // the roving tab stop
const bars = ref<HTMLElement[]>([])
const shown = computed(() => (active.value === null ? null : props.points[active.value] ?? null))
const describe = (p: ChartPoint) => `${day(p.day, 'medium')}: ${props.series.map((s) => (props.series.length > 1 ? `${s.label} ${num(p.values[s.id] ?? 0)}` : num(p.values[s.id] ?? 0))).join(t('states.chart.sep'))}`
function onKey(e: KeyboardEvent, i: number) {
  const to = rovingIndex(e.key, i, props.points.length, { rtl: getComputedStyle(e.currentTarget as HTMLElement).direction === 'rtl' })
  if (to < 0) return
  e.preventDefault()
  stop.value = to
  bars.value[to]?.focus()
}
const table = ref(false)
</script>

<template>
  <div>
    <ul v-if="series.length > 1" class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-caption text-muted" :aria-label="t('states.chart.legend')">
      <li v-for="s in series" :key="s.id" class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-xs" :class="s.color" aria-hidden="true" />{{ s.label }}</li>
    </ul>

    <p v-if="empty" class="grid h-40 place-items-center rounded-control bg-surface-sunken px-4 text-center text-sm text-muted">{{ emptyText }}</p>
    <template v-else>
      <div class="flex gap-2" dir="ltr">
        <!-- the scale: the value of each gridline -->
        <div class="flex h-40 shrink-0 flex-col justify-between text-end text-caption text-muted tabular-nums" aria-hidden="true">
          <span v-for="tick in [...scale.ticks].reverse()" :key="tick" class="-my-2 leading-4">{{ num(tick) }}</span>
        </div>
        <div class="min-w-0 flex-1">
          <div class="relative h-40">
            <div class="pointer-events-none absolute inset-0 flex flex-col justify-between" aria-hidden="true">
              <span v-for="(tick, i) in scale.ticks" :key="tick" class="border-t" :class="i === scale.ticks.length - 1 ? 'border-line-strong' : 'border-dashed border-line'" />
            </div>
            <div class="absolute inset-0 flex items-end justify-around" role="group" :aria-label="t('states.chart.bars', { title })" :aria-describedby="`${uid}-hint`" @mouseleave="active = null">
              <button
                v-for="(p, i) in points" :key="p.day" ref="bars" type="button"
                class="flex h-full max-w-16 min-w-0 flex-1 flex-col justify-end px-px focus-visible:-outline-offset-2 sm:px-0.5"
                :tabindex="i === stop ? 0 : -1" :aria-label="describe(p)"
                @mouseenter="active = i" @focus="active = i; stop = i" @blur="active = null" @keydown="onKey($event, i)"
              >
                <span class="flex w-full flex-col-reverse gap-0.5 overflow-hidden rounded-t-sm transition-opacity duration-fast" :class="active !== null && active !== i ? 'opacity-55' : ''" :style="{ height: `${(totalOf(p) / scale.top) * 100}%` }">
                  <span v-for="s in series" v-show="(p.values[s.id] ?? 0) > 0" :key="s.id" :class="s.color" :style="{ flex: `${p.values[s.id] ?? 0} 0 0%` }" />
                </span>
              </button>
            </div>
          </div>
          <div class="mt-1.5 flex justify-between gap-2 text-caption text-muted" aria-hidden="true">
            <span v-for="d in axisDays" :key="d">{{ day(d) }}</span>
          </div>
        </div>
      </div>
      <!-- the readout: the hovered or focused bar, else how to read the chart (not on a touch screen: a tap shows the bar) -->
      <p class="mt-2 min-h-10 text-sm" data-test="chart-readout">
        <template v-if="shown">
          <span class="font-semibold">{{ day(shown.day, 'medium') }}</span>
          <span v-for="s in series" :key="s.id" class="ms-3 inline-flex items-center gap-1.5">
            <span class="h-0.5 w-3" :class="s.color" aria-hidden="true" /><span class="font-semibold tabular-nums">{{ num(shown.values[s.id] ?? 0) }}</span><span v-if="series.length > 1" class="text-muted">{{ s.label }}</span>
          </span>
        </template>
        <span v-else :id="`${uid}-hint`" class="text-caption text-muted [@media(hover:none)]:sr-only">{{ t('states.chart.hint') }}</span>
      </p>
      <span v-if="shown" :id="`${uid}-hint`" class="sr-only">{{ t('states.chart.hint') }}</span>
    </template>

    <button type="button" class="relative mt-1 inline-flex items-center gap-1 text-sm font-semibold text-indigo hit-44 hover:underline" :aria-expanded="table" :aria-controls="`${uid}-table`" @click="table = !table">
      <UiIcon name="chevronDown" :size="14" class="transition-transform duration-fast" :class="table ? 'rotate-180' : ''" />{{ table ? t('states.chart.hideTable') : t('states.chart.showTable') }}
    </button>
    <div v-show="table" :id="`${uid}-table`" class="mt-2 max-h-64 overflow-auto rounded-control border border-line">
      <table class="w-full text-sm">
        <caption class="sr-only">{{ title }}</caption>
        <thead>
          <tr class="border-b border-line text-caption text-muted">
            <th scope="col" class="px-3 py-2 text-start font-semibold">{{ t('states.chart.day') }}</th>
            <th v-for="s in series" :key="s.id" scope="col" class="px-3 py-2 text-end font-semibold">{{ s.label }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="p in points" :key="p.day" class="border-b border-line last:border-0">
            <th scope="row" class="px-3 py-1.5 text-start font-normal whitespace-nowrap">{{ day(p.day, 'medium') }}</th>
            <td v-for="s in series" :key="s.id" class="px-3 py-1.5 text-end tabular-nums">{{ num(p.values[s.id] ?? 0) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
