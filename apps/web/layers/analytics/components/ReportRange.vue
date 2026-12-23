<script setup lang="ts">
import { REPORT_PRESETS } from '../../ui/utils/daterange'

/**
 * The period of a report: quick ranges, or any two days of the last years. Days are the workspace's calendar days, so
 * "today" means the same to everyone in the team. `comparable` adds "Compare: previous period".
 */
const props = withDefaults(defineProps<{ max?: number; comparable?: boolean }>(), { max: undefined, comparable: false })
const { t } = useI18n()
const { picked, today, compare } = useReportRange({ max: props.max })
const choice = computed({ get: () => (compare.value ? 'previous' : 'none'), set: (v: string) => (compare.value = v === 'previous') })
</script>

<template>
  <UiDateRange v-model="picked" class="shrink-0" :label="t('reports.range.label')" :today="today" :max="today" :presets="[...REPORT_PRESETS]" :clearable="false" />
  <ReportChip v-if="comparable" v-model="choice" :label="t('reports.compare.label')" :options="[{ value: 'previous', label: t('reports.compare.previous') }, { value: 'none', label: t('reports.compare.none') }]" />
</template>
