<script setup lang="ts">
import { MAX_RANGES, WEEKDAYS, copyChanges, copyDay, dayErrors, nextRange, timeOptions, toMinutes, type Weekday, type WeekHours } from '../utils/teamHours'

/**
 * The weekly hours editor (#59): each weekday is closed, or open in up to four ranges (a split day: 10:00–14:00 and
 * 17:00–22:00). Times are picked from half-hour steps, so nothing is typed wrong; what can still go wrong (an end
 * before its start, two ranges that overlap) is said under the day. Used for the workspace's hours and an agent's shift.
 */
const props = withDefaults(defineProps<{ disabled?: boolean; /** Inside a card that already has a border. */ plain?: boolean }>(), { disabled: false, plain: false })
const week = defineModel<WeekHours>({ required: true })
const { t, locale } = useI18n()
const uid = useId()

/** "09:30" as the reader's clock shows it (Western digits), "24:00" as "midnight". */
function timeLabel(value: string): string {
  const m = toMinutes(value)
  if (m === null) return value
  if (m === 1440) return t('teamHours.hours.midnight')
  return new Intl.DateTimeFormat(intlLocale(locale.value), { hour: 'numeric', minute: '2-digit', timeZone: 'UTC' }).format(new Date(Date.UTC(2020, 0, 1, Math.floor(m / 60), m % 60)))
}
const options = (end: boolean, current: string) => timeOptions(end, current).map((v) => ({ value: v, label: timeLabel(v) }))
const errors = computed(() => Object.fromEntries(WEEKDAYS.map((d) => [d, dayErrors(week.value[d])])) as Record<Weekday, ReturnType<typeof dayErrors>>)
const firstError = (d: Weekday) => errors.value[d].find((e) => e) ?? null

const confirm = useConfirm()
/** One day's hours on all seven. It replaces what the other days hold, so it asks first (nothing to ask when they already match). */
async function copyToAll(d: Weekday) {
  const changed = copyChanges(week.value, d)
  if (!changed) return
  const day = t(`teamHours.days.${d}`)
  if (!(await confirm({ title: t('teamHours.hours.copyConfirm.title', { day }), body: t(week.value[d].length ? 'teamHours.hours.copyConfirm.body' : 'teamHours.hours.copyConfirm.bodyClosed', { day, n: formatNumber(changed, locale.value) }, changed), confirmLabel: t('teamHours.hours.copyConfirm.yes') }))) return
  week.value = copyDay(week.value, d)
}
function setOpen(d: Weekday, open: boolean) {
  week.value = { ...week.value, [d]: open ? [nextRange([])!] : [] }
}
function add(d: Weekday) {
  const r = nextRange(week.value[d])
  if (r) week.value = { ...week.value, [d]: [...week.value[d], r] }
}
function remove(d: Weekday, i: number) {
  week.value = { ...week.value, [d]: week.value[d].filter((_, j) => j !== i) }
}
function setTime(d: Weekday, i: number, key: 'from' | 'to', value: string) {
  week.value = { ...week.value, [d]: week.value[d].map((r, j) => (j === i ? { ...r, [key]: value } : r)) }
}
const canAdd = (d: Weekday) => week.value[d].length < MAX_RANGES && nextRange(week.value[d]) !== null
const select = 'h-9 min-w-0 flex-1 appearance-none max-md:h-11 max-md:text-base md:max-w-28 rounded-control border bg-surface px-3 text-body outline-none transition-[border-color,box-shadow] duration-fast focus:border-indigo focus:shadow-focus disabled:cursor-not-allowed disabled:bg-surface-sunken disabled:text-muted'
</script>

<template>
  <ul class="divide-y divide-line-soft bg-surface" :class="plain ? '' : 'rounded-card border border-line'" data-hours-editor>
    <li v-for="d in WEEKDAYS" :key="d" class="grid gap-x-4 gap-y-2 px-4 py-2 md:grid-cols-[9.5rem_minmax(0,1fr)]" :data-day="d">
      <div class="flex min-h-9 items-center justify-between gap-3 md:justify-start">
        <UiSwitch :model-value="week[d].length > 0" :label="t('teamHours.hours.openOn', { day: t(`teamHours.days.${d}`) })" hide-label :disabled="props.disabled" @update:model-value="setOpen(d, $event)" />
        <span :id="`${uid}-${d}`" class="font-semibold max-md:order-first">{{ t(`teamHours.days.${d}`) }}</span>
      </div>
      <div class="min-w-0">
        <p v-if="!week[d].length" class="flex min-h-9 items-center text-muted">{{ t('teamHours.hours.closed') }}</p>
        <div v-else class="flex flex-wrap items-center gap-x-4 gap-y-2">
          <div v-for="(r, i) in week[d]" :key="i" class="flex items-center gap-2 max-md:w-full" role="group" :aria-labelledby="`${uid}-${d}`">
            <select :value="r.from" :class="[select, errors[d][i] ? 'border-danger' : 'border-line-strong']" :disabled="props.disabled" :aria-label="t('teamHours.hours.from')" :aria-invalid="!!errors[d][i] || undefined" @change="setTime(d, i, 'from', ($event.target as HTMLSelectElement).value)">
              <option v-for="o in options(false, r.from)" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
            <span class="shrink-0 text-muted" aria-hidden="true">{{ t('teamHours.hours.to') }}</span>
            <select :value="r.to" :class="[select, errors[d][i] ? 'border-danger' : 'border-line-strong']" :disabled="props.disabled" :aria-label="t('teamHours.hours.until')" :aria-invalid="!!errors[d][i] || undefined" @change="setTime(d, i, 'to', ($event.target as HTMLSelectElement).value)">
              <option v-for="o in options(true, r.to)" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
            <UiButton v-if="!props.disabled" icon="trash" variant="ghost" size="sm" :label="t('teamHours.hours.removeRange', { day: t(`teamHours.days.${d}`) })" @click="remove(d, i)" />
          </div>
          <p v-if="firstError(d)" class="w-full text-caption text-danger" role="alert">{{ t(`teamHours.hours.errors.${firstError(d)}`) }}</p>
          <div v-if="!props.disabled" class="flex flex-wrap gap-x-4 md:ms-auto">
            <button v-if="canAdd(d)" type="button" class="inline-flex min-h-9 items-center gap-1 text-caption text-indigo hover:underline" :aria-label="t('teamHours.hours.addFor', { day: t(`teamHours.days.${d}`) })" @click="add(d)"><UiIcon name="plus" :size="14" />{{ t('teamHours.hours.add') }}</button>
            <button type="button" class="inline-flex min-h-9 items-center gap-1 text-caption text-indigo hover:underline" :aria-label="t('teamHours.hours.copyFrom', { day: t(`teamHours.days.${d}`) })" @click="copyToAll(d)"><UiIcon name="copy" :size="14" />{{ t('teamHours.hours.copy') }}</button>
          </div>
        </div>
      </div>
    </li>
  </ul>
</template>
