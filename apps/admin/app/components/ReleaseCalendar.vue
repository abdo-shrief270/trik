<script setup lang="ts">
import type { FeatureChange } from '~/utils/features'

/**
 * Six weeks of releases (H24), from Saturday, in Cairo days. A scheduled release can be dragged to another day (`move`,
 * keeping its hour); the same is in the panel that opens on a click, for a keyboard and for touch.
 */
export interface CalendarEntry { id: string; feature: string; at: string; stopped?: boolean; change?: FeatureChange }
const props = defineProps<{ weeks: string[][]; entries: CalendarEntry[]; today: string; current?: string | null; mayMove: boolean }>()
const emit = defineEmits<{ pick: [entry: CalendarEntry]; move: [entry: CalendarEntry, day: string] }>()
const { t, locale } = useI18n()
const w = useFeatureWords()
const days = computed(() => byCairoDay(props.entries))
const weekdays = computed(() => props.weeks[0]!.map((d) => new Intl.DateTimeFormat(intlLocale(locale.value), { weekday: 'short', timeZone: 'UTC' }).format(new Date(`${d}T12:00:00Z`))))
const label = (d: string, i: number) => (d.endsWith('-01') || i === 0 ? formatDate(`${d}T12:00:00Z`, locale.value, 'short', 'UTC') : w.num(Number(d.slice(8))))
const movable = (e: CalendarEntry) => props.mayMove && (e.change?.status === 'scheduled' || e.change?.status === 'held')
const dragging = ref<CalendarEntry | null>(null)
const over = ref<string | null>(null)
function drop(day: string) {
  const e = dragging.value
  dragging.value = null
  over.value = null
  if (e && day >= props.today && cairoDay(e.at) !== day) emit('move', e, day)
}
const look = (e: CalendarEntry) => (props.current === e.id ? 'bg-indigo text-white' : e.stopped ? 'bg-danger-bg text-danger' : e.change?.status === 'done' ? 'bg-surface-sunken text-soft' : e.change?.status === 'cancelled' ? 'bg-surface-sunken text-muted line-through' : e.change?.status === 'held' ? 'bg-warning-bg text-warning' : 'bg-indigo-soft text-indigo-strong')
</script>

<template>
  <table class="w-full table-fixed border-collapse">
    <caption class="sr-only">{{ t('rel.calendarOf') }}</caption>
    <thead><tr class="border-b border-line bg-surface-page text-caption text-muted"><th v-for="d in weekdays" :key="d" scope="col" class="px-2 py-2 text-start font-medium">{{ d }}</th></tr></thead>
    <tbody>
      <tr v-for="(week, wi) in weeks" :key="week[0]">
        <td
          v-for="(d, di) in week" :key="d" class="h-28 border-line p-1 align-top" :class="[di ? 'border-s' : '', wi ? 'border-t' : '', over === d ? 'bg-surface-selected' : d < today ? 'bg-surface-page' : '']"
          @dragover="dragging && d >= today && ($event.preventDefault(), over = d)" @dragleave="over = over === d ? null : over" @drop.prevent="drop(d)"
        >
          <p class="mb-1 px-1 text-caption" :class="d === today ? '' : 'text-muted'"><time :datetime="d" :class="d === today ? 'rounded-pill bg-indigo px-1.5 py-0.5 font-semibold text-white' : ''">{{ label(d, wi * 7 + di) }}</time><span v-if="d === today" class="ms-1 text-muted">{{ t('when.today') }}</span></p>
          <ul class="flex flex-col gap-1">
            <li v-for="e in days.get(d) ?? []" :key="e.id">
              <button
                type="button" class="w-full rounded-chip px-1.5 py-1 text-start text-xs leading-4 hover:opacity-85" :class="[look(e), movable(e) ? 'cursor-grab' : '']" :draggable="movable(e)" :aria-current="current === e.id ? 'true' : undefined"
                @click="emit('pick', e)" @dragstart="dragging = e; $event.dataTransfer?.setData('text/plain', e.id)" @dragend="dragging = null; over = null"
              >
                <span class="block font-medium break-words">{{ w.name(e.feature) }}</span>
                <span class="flex items-center justify-between gap-1"><span class="min-w-0 break-words">{{ e.stopped ? t('ff.emergency.off') : w.change(e.change!) }}</span><UiIcon :name="e.stopped ? 'ban' : e.change?.status === 'done' ? 'check' : e.change?.status === 'cancelled' ? 'x' : movable(e) ? 'dots' : 'clock'" :size="12" class="shrink-0" /></span>
              </button>
            </li>
          </ul>
        </td>
      </tr>
    </tbody>
  </table>
</template>
