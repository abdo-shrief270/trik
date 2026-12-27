<script setup lang="ts">
import type { components } from '~/types/api'
import type { DateRange } from '../../ui/utils/daterange'

/** Deals won and lost between two days, and why the lost ones were (W14, "Report"). */
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const { currency, timeZone } = useWorkspaceSettings()
const explain = useCrmError()
const today = computed(() => todayIn(timeZone.value))
const range = ref<DateRange | null>(null)
const report = ref<components['schemas']['PipelineReport'] | null>(null)
const failure = ref('')
let run = 0
async function load(quiet = false) {
  if (!open.value) return
  const mine = ++run
  if (!quiet) report.value = null
  failure.value = ''
  try {
    const data = (await call(useApi().GET('/crm/pipeline/report', { params: { ...inWorkspace(), query: range.value ?? {} } }))).data
    if (mine === run) report.value = data
  } catch (e) {
    if (mine === run && !quiet) failure.value = explain(e)
  }
}
watch(open, (v) => { if (v) { range.value ??= presetRange('last30', today.value) } })
watch([open, range], () => load())
useLive('deals', () => load(true), { gap: 5_000, when: () => open.value })
const num = (n: number) => formatNumber(n, locale.value)
const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
</script>

<template>
  <UiModal v-model="open" size="md" :title="t('crm.report.title')">
    <UiDateRange v-model="range" :label="t('crm.report.period')" :today="today" :max="today" :min="addDays(today, -365)" />
    <UiErrorState v-if="failure" compact class="mt-3" :message="failure" @retry="load" />
    <UiSkeletonRows v-else-if="!report" class="mt-4" shape="lines" :rows="5" />
    <template v-else>
      <dl class="mt-4 grid grid-cols-3 gap-px overflow-hidden rounded-card border border-line bg-line">
        <div class="bg-surface px-3 py-2.5"><dt class="text-caption text-muted">{{ t('crm.report.won') }}</dt><dd><span class="block text-title font-semibold">{{ num(report.won.count) }}</span><bdi class="text-caption text-muted">{{ money(report.won.value) }}</bdi></dd></div>
        <div class="bg-surface px-3 py-2.5"><dt class="text-caption text-muted">{{ t('crm.report.lost') }}</dt><dd><span class="block text-title font-semibold">{{ num(report.lost.count) }}</span><bdi class="text-caption text-muted">{{ money(report.lost.value) }}</bdi></dd></div>
        <div class="bg-surface px-3 py-2.5"><dt class="text-caption text-muted">{{ t('crm.report.rate') }}</dt><dd class="text-title font-semibold">{{ formatPercent(report.win_rate, locale, 0) }}</dd></div>
      </dl>
      <h3 class="mt-5 font-semibold">{{ t('crm.report.why') }}</h3>
      <p v-if="!report.lost_by_reason.length" class="mt-1 text-muted">{{ t('crm.report.noneLost') }}</p>
      <ul v-else class="mt-2 space-y-3">
        <li v-for="r in report.lost_by_reason" :key="r.reason_id ?? 'none'">
          <p class="flex justify-between gap-3"><bdi>{{ r.label ?? t('crm.lost.noReason') }}</bdi><span class="text-muted tabular-nums">{{ num(r.count) }} · {{ formatPercent(r.share, locale, 0) }}</span></p>
          <UiProgress class="mt-1" :value="Math.round(r.share * 100)" :label="r.label ?? t('crm.lost.noReason')" />
        </li>
      </ul>
    </template>
    <template #footer><UiButton variant="secondary" @click="open = false">{{ t('ui.close') }}</UiButton></template>
  </UiModal>
</template>
