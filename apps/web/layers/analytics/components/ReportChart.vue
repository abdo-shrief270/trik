<script lang="ts">
import { axisDays, niceScale } from '../utils/charts'

export interface ChartSeries { id: string; label: string; fill: 'indigo' | 'success' | 'danger' | 'muted' }
/** `values` is empty for a day the report has no numbers for: it keeps its place and reads "–", never 0. */
export interface ChartDay { date: string; values: number[] }
</script>

<script setup lang="ts">
/**
 * A column per day, in a card: one series, or a few stacked (confirmed, cancelled, still open). Drawn by hand as SVG at the
 * card's real width, so the words keep their size. Time runs left to right in both languages, as drawn. Pointing at a day, or
 * moving to it with the arrow keys, reads it out; "Table" shows the same days as numbers.
 * Colour is never alone: stacked series have a legend, a fixed order and a gap between them.
 */
const props = withDefaults(defineProps<{
  title: string
  sub?: string
  /** One sentence for a screen reader. */
  label: string
  days: ChartDay[]
  series: ChartSeries[]
  format: (value: number) => string
  /** Short labels of the axis ("9k"). */
  axis?: (value: number) => string
  /** Name the highest day above its column. */
  peak?: boolean
}>(), { sub: undefined, axis: undefined, peak: false })
const { t, locale } = useI18n()

const TOP = 18
const BOTTOM = 24
const LEFT = 48
const box = ref<HTMLElement | null>(null)
const width = ref(640)
const H = computed(() => (width.value < 480 ? 130 : 200))
let observer: ResizeObserver | undefined
// the drawing leaves the page while the table is shown, and comes back as another element
watch(box, (el) => {
  observer?.disconnect()
  if (!el) return
  width.value = el.clientWidth || 640
  if (typeof ResizeObserver !== 'function') return
  observer = new ResizeObserver((e) => (width.value = e[0]?.contentRect.width || width.value))
  observer.observe(el)
}, { flush: 'post' })
onBeforeUnmount(() => observer?.disconnect())

const FILL = { indigo: 'fill-indigo', success: 'fill-success', danger: 'fill-danger/75', muted: 'fill-line-strong/50' } as const
const KEY = { indigo: 'bg-indigo', success: 'bg-success', danger: 'bg-danger/75', muted: 'bg-line-strong/50' } as const
const total = (d: ChartDay) => d.values.reduce((a, b) => a + b, 0)
const scale = computed(() => niceScale(props.days.map(total)))
const y = (v: number) => TOP + ((scale.value.max - v) / (scale.value.max - scale.value.min)) * H.value
const step = computed(() => (width.value - LEFT - 4) / Math.max(1, props.days.length))
const bar = computed(() => Math.max(1, Math.min(40, step.value - (step.value > 8 ? 4 : step.value > 3 ? 1 : 0))))
const x = (i: number) => LEFT + i * step.value + (step.value - bar.value) / 2
const columns = computed(() => props.days.map((d) => {
  let base = 0
  return d.values.map((v, s) => {
    const from = base
    base += v
    // a 2 px gap between stacked parts, taken from the upper one
    const a = y(Math.max(from, base))
    const h = Math.max(v === 0 ? 0 : 1, Math.abs(y(from) - y(base)) - (from > 0 ? 2 : 0))
    return { y: a, h, s }
  })
}))
// the drawing runs left to right: an Arabic label inside it keeps its own direction ("22 ديسمبر", not "ديسمبر 22")
const own = (text: string) => (locale.value === 'ar' ? `\u2067${text}\u2069` : text)
const day = (d: string) => formatDate(`${d}T12:00:00`, locale.value, 'short')
const labels = computed(() => axisDays(props.days.length, Math.max(2, Math.floor((width.value - LEFT) / 84))))
const top = computed(() => props.days.reduce((best, d, i) => (total(d) > total(props.days[best]!) ? i : best), 0))
const text = (v: number | undefined) => (v === undefined ? '–' : props.format(v))
const axisText = (v: number) => own((props.axis ?? props.format)(v))

const table = ref(false)
const at = ref<number | null>(null)
const on = computed(() => (at.value === null ? null : props.days[at.value] ?? null))
function point(e: PointerEvent) {
  const left = (e.currentTarget as SVGElement).getBoundingClientRect().left
  const i = Math.floor((e.clientX - left - LEFT) / step.value)
  at.value = i >= 0 && i < props.days.length ? i : null
}
function onKey(e: KeyboardEvent) {
  const last = props.days.length - 1
  if (last < 0) return
  const to = { ArrowLeft: (at.value ?? last + 1) - 1, ArrowRight: (at.value ?? -1) + 1, Home: 0, End: last }[e.key]
  if (e.key === 'Escape') at.value = null
  if (to === undefined) return
  e.preventDefault()
  at.value = Math.max(0, Math.min(last, to))
}
const el = ref<Element | null>(null)
const seen = useInView(el, { once: true })
const tableColumns = computed(() => [{ id: 'date', label: t('results.day') }, ...props.series.map((s) => ({ id: s.id, label: s.label, numeric: true }))])
const rows = computed(() => [...props.days].reverse().map((d) => ({ id: d.date, date: formatDate(`${d.date}T12:00:00`, locale.value, 'medium'), ...Object.fromEntries(props.series.map((s, i) => [s.id, text(d.values[i])])) })))
</script>

<template>
  <section class="min-w-0 rounded-card border border-line bg-surface px-4 pt-3 pb-3" :aria-label="title">
    <header class="flex flex-wrap items-center gap-x-3 gap-y-1">
      <h2 class="text-title font-semibold">{{ title }}</h2>
      <p v-if="sub" class="text-caption text-muted">{{ sub }}</p>
      <ul v-if="series.length > 1 && !table" class="flex flex-wrap gap-x-3 gap-y-1 text-caption text-muted md:ms-auto">
        <li v-for="s in series" :key="s.id" class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-[2px]" :class="KEY[s.fill]" aria-hidden="true" />{{ s.label }}</li>
      </ul>
      <UiButton size="sm" variant="ghost" :class="series.length > 1 && !table ? '' : 'ms-auto'" :aria-pressed="table" @click="table = !table">{{ t(table ? 'reports.chart.chart' : 'reports.chart.table') }}</UiButton>
    </header>

    <UiTable v-if="table" class="mt-2" :caption="title" :columns="tableColumns" :rows="rows" density="compact" sticky max-height="15.5rem" />
    <div v-else ref="box" class="relative mt-1">
      <!-- the day being pointed at, in words; its place is kept so nothing jumps -->
      <p class="min-h-[18px] text-caption" aria-live="polite">
        <template v-if="on"><span class="text-muted">{{ day(on.date) }}</span><template v-for="(s, i) in series" :key="s.id"> · <bdi class="font-semibold tabular-nums">{{ text(on.values[i]) }}</bdi><span v-if="series.length > 1" class="text-muted">{{ ' ' }}{{ s.label }}</span></template></template>
      </p>
      <svg
        ref="el"
        style="direction: ltr"
        :width="width"
        :height="TOP + H + BOTTOM"
        class="block touch-pan-y select-none"
        role="img"
        tabindex="0"
        :aria-label="label"
        @pointermove="point"
        @pointerdown="point"
        @pointerleave="at = null"
        @blur="at = null"
        @keydown="onKey"
      >
        <g v-for="tick in scale.ticks" :key="tick">
          <line :x1="LEFT" :x2="width" :y1="y(tick)" :y2="y(tick)" class="stroke-line-soft" stroke-width="1" />
          <text :x="LEFT - 8" :y="y(tick) + 4" text-anchor="end" class="fill-muted text-micro tabular-nums">{{ axisText(tick) }}</text>
        </g>
        <rect v-if="at !== null" :x="LEFT + at * step" :y="TOP" :width="step" :height="H" class="fill-ink/5" />
        <g v-for="(parts, i) in columns" :key="days[i]!.date" :class="seen ? 'ui-draw-bar' : 'invisible'" :style="{ '--i': Math.min(i, 12), transformBox: 'fill-box' }">
          <rect v-for="p in parts" :key="p.s" :x="x(i)" :y="p.y" :width="bar" :height="p.h" :rx="Math.min(3, bar / 4)" :class="FILL[series[p.s]?.fill ?? 'indigo']" />
          <rect v-if="total(days[i]!) === 0" :x="x(i)" :y="y(0) - 2" :width="bar" height="2" class="fill-line" />
        </g>
        <text v-if="peak && days.length && total(days[top]!) > 0" :x="Math.min(width - 24, Math.max(LEFT + 20, x(top) + bar / 2))" :y="y(total(days[top]!)) - 6" text-anchor="middle" class="fill-ink text-micro font-semibold tabular-nums">{{ axisText(total(days[top]!)) }}</text>
        <text v-for="i in labels" :key="`l${i}`" :x="Math.min(width - 2, x(i) + bar / 2)" :y="TOP + H + 18" :text-anchor="i === days.length - 1 && days.length > 1 ? 'end' : 'middle'" class="fill-muted text-micro">{{ own(day(days[i]!.date)) }}</text>
      </svg>
    </div>
  </section>
</template>
