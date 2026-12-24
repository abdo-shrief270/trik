<script setup lang="ts">
import type { DatePreset, DateRange } from '../utils/daterange'
import UiSheet from './UiSheet.vue'

/**
 * A date range: quick ranges (today, last 7 days, this month…) and two months to pick any other. Analytics,
 * orders, the audit log, exports (M4).
 *
 *   <UiDateRange v-model="range" :label="t('reports.periodLabel')" :today="todayIn(zone)" :max="todayIn(zone)" />
 *
 * - The model is `{ from, to }` as "YYYY-MM-DD" (both ends included), or `null` for "any time" (`clearable`).
 *   Nothing changes until "Apply"; a quick range applies at once.
 * - `today`: today's date where the workspace is (`todayIn(timeZone)`); the quick ranges count back from it.
 *   `min` / `max` bound what can be picked. `week-start`: 6 (Saturday, Egypt) by default.
 * - `presets`: which quick ranges to offer, in order. `compare` + `v-model:compare` adds "Compare with the N days
 *   before" (read the earlier range with `previousRange()`).
 * - The trigger is a filter chip that names the range ("Last 7 days", or "16 Dec to 22 Dec 2026"). On a phone the
 *   picker is a bottom sheet with one month.
 * - Keyboard: arrows move by day and week (mirrored in RTL), PageUp / PageDown by month, Enter or Space picks,
 *   Esc closes and returns focus to the chip. Each day's name is its full date. Western digits in both languages.
 */
const props = withDefaults(defineProps<{
  label: string
  today?: string
  min?: string
  max?: string
  presets?: DatePreset[]
  weekStart?: number
  clearable?: boolean
  compare?: boolean
  disabled?: boolean
}>(), { today: undefined, min: undefined, max: undefined, presets: () => [...DATE_PRESETS], weekStart: 6, clearable: false, compare: false, disabled: false })
const model = defineModel<DateRange | null>({ default: null })
const compareOn = defineModel<boolean>('compareOn', { default: false })
const { t, locale } = useI18n()
const id = useId()

const now = computed(() => props.today ?? todayIn('UTC'))
const open = ref(false)
const phone = useMediaQuery('(max-width: 47.99rem)', false)
const root = ref<HTMLElement | null>(null)
const panel = ref<HTMLElement | { $el: HTMLElement } | null>(null)
const panelEl = (): HTMLElement | null => (panel.value && '$el' in panel.value ? panel.value.$el : panel.value)

// the draft: what is being picked, applied only on "Apply"
const draft = ref<DateRange | null>(null)
const anchor = ref<string | null>(null) // first click of a new range
const hover = ref<string | null>(null)
const view = ref(monthStart(now.value)) // the first of the two months shown
const focusDay = ref(now.value)

const shownRange = computed<DateRange | null>(() => {
  if (anchor.value) return orderRange(anchor.value, hover.value ?? anchor.value)
  return draft.value
})
const months = computed(() => (phone.value ? [view.value] : [view.value, addMonths(view.value, 1)]))
const weekdays = computed(() => weekdayLabels(locale.value, props.weekStart))
const preset = computed(() => matchPreset(model.value, now.value, props.presets))
const draftPreset = computed(() => (anchor.value ? null : matchPreset(draft.value, now.value, props.presets)))
const chipValue = computed(() => {
  if (!model.value) return undefined
  if (preset.value) return t(`ui.dateRange.presets.${preset.value}`)
  return rangeText(model.value)
})
function rangeText(r: DateRange): string {
  if (r.from === r.to) return calendarDayLabel(r.from, locale.value)
  const sameYear = r.from.slice(0, 4) === r.to.slice(0, 4)
  return t('ui.dateRange.fromTo', { from: calendarDayLabel(r.from, locale.value, sameYear ? 'short' : 'medium'), to: calendarDayLabel(r.to, locale.value) })
}
const summary = computed(() => {
  const r = shownRange.value
  if (!r) return t('ui.dateRange.pick')
  const n = rangeDays(r)
  return `${rangeText(r)} · ${t('ui.dateRange.days', { n: formatNumber(n, locale.value) }, n)}`
})
const disabledDay = (day: string) => (!!props.min && day < props.min) || (!!props.max && day > props.max)

function show() {
  if (props.disabled) return
  draft.value = model.value ? { ...model.value } : null
  anchor.value = null
  hover.value = null
  const end = model.value?.to ?? now.value
  view.value = phone.value ? monthStart(end) : addMonths(end, -1)
  focusDay.value = clampDay(end, props.min, props.max)
  open.value = true
}
function close(refocus = true) {
  if (!open.value) return
  open.value = false
  if (refocus) nextTick(() => root.value?.querySelector<HTMLElement>('button')?.focus())
}
function apply() {
  if (draft.value && !anchor.value) model.value = draft.value
  close()
}
function usePreset(p: DatePreset) {
  const r = presetRange(p, now.value)
  model.value = { from: clampDay(r.from, props.min, props.max), to: clampDay(r.to, props.min, props.max) }
  close()
}
function pick(day: string) {
  if (disabledDay(day)) return
  focusDay.value = day
  if (!anchor.value) { anchor.value = day; hover.value = day; return }
  draft.value = orderRange(anchor.value, day)
  anchor.value = null
  hover.value = null
}
function onDayKey(e: KeyboardEvent, day: string) {
  const to = dayForKey(day, e.key, getComputedStyle(e.currentTarget as HTMLElement).direction === 'rtl')
  if (!to) return
  e.preventDefault()
  const target = clampDay(to, props.min, props.max)
  focusDay.value = target
  if (anchor.value) hover.value = target
  // keep the focused day on screen
  const last = months.value[months.value.length - 1]!
  if (target < view.value) view.value = monthStart(target)
  else if (target > monthEnd(last)) view.value = addMonths(target, phone.value ? 0 : -1)
  nextTick(() => panelEl()?.querySelector<HTMLElement>(`[data-day="${target}"]`)?.focus())
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close() }
}
function onDocPointer(e: Event) {
  if (open.value && !phone.value && root.value && !root.value.contains(e.target as Node)) close(false)
}
onMounted(() => document.addEventListener('pointerdown', onDocPointer))
onBeforeUnmount(() => document.removeEventListener('pointerdown', onDocPointer))
// The panel is wide and tall (two months): moved sideways when the chip sits near the far edge, and above the chip when it
// would end below the window; with no room above either, the page scrolls until it is in view.
const shift = ref(0)
const lift = ref(0)
/** What can be seen of the box the panel scrolls in: above or below it (under the page's top bar) the panel would be cut off. */
function visible(): { top: number; bottom: number } {
  let [top, bottom] = [0, window.innerHeight]
  for (let box = root.value?.parentElement; box && box !== document.body; box = box.parentElement) {
    if (getComputedStyle(box).overflowY === 'visible') continue
    const b = box.getBoundingClientRect()
    if (b.height > 200) [top, bottom] = [Math.max(top, b.top), Math.min(bottom, b.bottom)] // a strip of chips that scrolls sideways is no room at all
  }
  return { top: top + 8, bottom: bottom - 8 }
}
function fit() {
  shift.value = 0
  lift.value = 0
  void nextTick(() => {
    const box = panelEl()?.getBoundingClientRect()
    if (!box || phone.value) return
    const room = document.documentElement.clientWidth - 8
    shift.value = box.right > room ? room - box.right : box.left < 8 ? 8 - box.left : 0
    const seen = visible()
    const under = box.bottom - seen.bottom
    const chip = root.value?.getBoundingClientRect()
    if (under <= 0 || !chip) return
    if (chip.top - seen.top >= box.height + 6) lift.value = chip.top - 6 - box.bottom
    else void nextTick(() => panelEl()?.scrollIntoView({ block: 'nearest' }))
  })
}
onMounted(() => window.addEventListener('resize', fit))
onBeforeUnmount(() => window.removeEventListener('resize', fit))
watch(open, async (on) => {
  if (!on || phone.value) return
  fit()
  await nextTick()
  // fit() puts the panel in view one tick later: a focus that scrolled now would scroll the page to where the panel was
  panelEl()?.querySelector<HTMLElement>(`[data-day="${focusDay.value}"]`)?.focus({ preventScroll: true })
})

const dayClass = (day: string) => {
  const at = dayInRange(day, shownRange.value)
  return [
    'relative grid h-8 w-full place-items-center text-caption tabular-nums transition-colors duration-fast focus-visible:z-10 max-md:h-10',
    at === 'from' || at === 'to' || at === 'both' ? 'rounded-chip bg-indigo font-semibold text-white' : at === 'inside' ? 'bg-indigo-soft text-indigo-strong' : 'rounded-chip hover:bg-surface-hover',
    disabledDay(day) ? 'cursor-not-allowed text-muted opacity-50 hover:bg-transparent' : '',
    day === now.value && !at ? 'font-semibold text-indigo' : '',
  ]
}
</script>

<template>
  <div ref="root" class="relative inline-flex" :class="open ? 'z-menu' : ''" @keydown="onKey">
    <UiFilterChip
      icon="calendar"
      :label="chipValue ?? label"
      :active="!!model"
      :clearable="clearable && !!model"
      :aria-label="chipValue ? `${label}: ${chipValue}` : label"
      aria-haspopup="dialog"
      :aria-expanded="open"
      :aria-controls="open ? id : undefined"
      :disabled="disabled"
      @click="open ? close() : show()"
      @clear="model = null"
    />

    <component
      :is="phone ? UiSheet : 'div'"
      v-if="open || phone"
      :id="phone ? undefined : id"
      ref="panel"
      v-bind="phone ? { modelValue: open, title: label, 'onUpdate:modelValue': (v: boolean) => { if (!v) close(false) } } : { role: 'dialog', 'aria-label': label }"
      :style="!phone && (shift || lift) ? { translate: `${shift}px ${lift}px` } : undefined"
      :class="phone ? '' : 'absolute start-0 top-full z-menu mt-1.5 flex w-max max-w-[calc(100vw-2rem)] scroll-my-2 rounded-card border border-line bg-surface-raised text-ink shadow-2'"
    >
      <div :class="phone ? 'flex flex-col' : 'contents'">
        <ul class="flex shrink-0 gap-0.5 p-2 md:w-40 md:flex-col md:border-e md:border-line max-md:-mx-2 max-md:overflow-x-auto" :aria-label="t('ui.dateRange.quick')">
          <li v-for="p in presets" :key="p" class="shrink-0">
            <button type="button" class="w-full rounded-control px-2.5 py-1.5 text-start whitespace-nowrap transition-colors duration-fast max-md:min-h-10" :class="draftPreset === p ? 'bg-indigo-soft font-semibold text-indigo-strong' : 'hover:bg-surface-hover'" :aria-pressed="draftPreset === p" @click="usePreset(p)">
              {{ t(`ui.dateRange.presets.${p}`) }}
            </button>
          </li>
        </ul>
        <div class="min-w-0">
          <div class="flex gap-5 p-3 pb-1">
            <div v-for="(m, mi) in months" :key="m" class="w-full md:w-56">
              <div class="flex items-center gap-1 pb-1.5">
                <UiButton v-if="mi === 0" icon="chevronRight" class="rotate-180" :label="t('ui.dateRange.previousMonth')" variant="ghost" size="sm" @click="view = addMonths(view, -1)" />
                <p class="flex-1 text-body font-semibold" :class="mi === 0 ? '' : 'ps-1'" aria-live="polite">{{ monthLabel(m, locale) }}</p>
                <UiButton v-if="mi === months.length - 1" icon="chevronRight" :label="t('ui.dateRange.nextMonth')" variant="ghost" size="sm" @click="view = addMonths(view, 1)" />
              </div>
              <table class="w-full table-fixed border-collapse" role="grid" :aria-label="monthLabel(m, locale)">
                <thead>
                  <tr><th v-for="w in weekdays" :key="w.long" scope="col" class="pb-1 text-micro font-medium text-muted" :abbr="w.long">{{ w.short }}</th></tr>
                </thead>
                <tbody>
                  <tr v-for="(week, wi) in monthGrid(m, weekStart)" :key="wi">
                    <td v-for="(day, di) in week" :key="di" class="p-0 py-px" role="gridcell">
                      <button
                        v-if="day"
                        type="button"
                        :data-day="day"
                        :tabindex="day === focusDay ? 0 : -1"
                        :class="dayClass(day)"
                        :aria-label="calendarDayLabel(day, locale, 'full')"
                        :aria-pressed="!!dayInRange(day, shownRange) && dayInRange(day, shownRange) !== 'inside'"
                        :aria-current="day === now ? 'date' : undefined"
                        :aria-disabled="disabledDay(day) || undefined"
                        @click="pick(day)"
                        @pointerenter="anchor && !disabledDay(day) ? (hover = day) : undefined"
                        @keydown="onDayKey($event, day)"
                      >{{ Number(day.slice(8)) }}</button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
          <div v-if="compare && draft && !anchor" class="px-3 pt-1 pb-2">
            <UiCheckbox v-model="compareOn" :label="t('ui.dateRange.compare', { n: formatNumber(rangeDays(draft), locale) }, rangeDays(draft))" />
          </div>
          <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line px-3 py-2.5">
            <p class="text-caption text-muted" :class="shownRange ? 'font-medium text-ink' : ''">{{ summary }}</p>
            <div class="flex gap-2 max-md:w-full max-md:[&>*]:flex-1">
              <UiButton size="sm" variant="secondary" @click="close()">{{ t('ui.cancel') }}</UiButton>
              <UiButton size="sm" :disabled="!draft || !!anchor" @click="apply">{{ t('ui.dateRange.apply') }}</UiButton>
            </div>
          </div>
        </div>
      </div>
    </component>
  </div>
</template>
