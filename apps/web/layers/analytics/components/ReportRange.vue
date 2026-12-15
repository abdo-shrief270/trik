<script setup lang="ts">
import { RANGE_PRESETS, type RangePreset } from '../utils/reports'

/**
 * The period of a report: a few ready ranges, or two days of your own. Days are the workspace's calendar days
 * (its time zone is named under the fields), so "today" means the same to everyone in the team.
 */
const { t, locale } = useI18n()
const { state, range, problem, today, timeZone } = useReportRange()

const options = computed(() => RANGE_PRESETS.map((p) => ({ value: p, label: t(`reports.range.${p}`) })))
const preset = computed({
  get: () => state.value.preset as string,
  set: (v: string) => {
    // "Custom" starts from the days on screen, so the fields are never empty
    if (v === 'custom' && state.value.preset !== 'custom') Object.assign(state.value, { from: range.value.from, to: range.value.to })
    state.value.preset = v as RangePreset
  },
})
const day = (d: string) => formatDate(`${d}T12:00:00`, locale.value, 'medium')
const shown = computed(() => (range.value.from === range.value.to ? day(range.value.from) : t('reports.range.span', { from: day(range.value.from), to: day(range.value.to) })))
</script>

<template>
  <div class="flex flex-col gap-2">
    <div class="flex flex-wrap items-end gap-2">
      <UiSelect v-model="preset" class="w-full sm:w-48" :label="t('reports.range.label')" hide-label :options="options" />
      <template v-if="state.preset === 'custom'">
        <UiDateField v-model="state.from" class="min-w-0 flex-1 sm:w-44 sm:flex-none" :label="t('reports.range.from')" hide-label :max="state.to || today" />
        <UiDateField v-model="state.to" class="min-w-0 flex-1 sm:w-44 sm:flex-none" :label="t('reports.range.to')" hide-label :min="state.from" :max="today" />
      </template>
    </div>
    <p v-if="problem" class="text-caption text-danger" role="alert">{{ t(`reports.range.problem.${problem}`) }}</p>
    <p v-else class="text-caption text-muted"><bdi>{{ shown }}</bdi> · {{ t('reports.range.zone', { zone: timeZone, offset: zoneOffsetLabel(timeZone) }) }}</p>
  </div>
</template>
