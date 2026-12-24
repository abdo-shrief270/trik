<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportBar } from '../../components/ReportBars.vue'
import type { ReportKpi } from '../../components/ReportKpis.vue'
import { everyDay, pointsDelta } from '../../utils/charts'
import { shareOf } from '../../utils/reports'

/** The confirmation report (W21, #142): how many COD orders are confirmed, how fast, by whom, and why the rest were cancelled. */
type Report = components['schemas']['ConfirmationReport']

const { t, num, pct, points, locale } = useReportText()
const { can } = usePermissions()
const { enabled } = useFeatures()
const { range, before, key, days, last90 } = useReportRange()
const phone = usePhone()

const report = useReport<Report>('confirmation', () => useApi().GET('/analytics/confirmation', { params: { ...inWorkspace(), query: { ...range.value } } }), [key])
const { data } = report
const earlier = useReportExtra('confirmation-before', () => !!before.value, () => useApi().GET('/analytics/confirmation', { params: { ...inWorkspace(), query: { ...before.value! } } }), [key])

const minutes = (m?: number | null) => {
  if (m == null) return '–'
  if (m < 59.5) return t(`confirmationReport.minutes.${pluralForm(Math.round(m), locale.value)}`, { n: Math.round(m) })
  const hours = Math.round(m / 6) / 10
  return t(`confirmationReport.hours.${pluralForm(hours, locale.value)}`, { n: num(hours, 1) })
}
const kpis = computed<ReportKpi[]>(() => {
  const r = data.value
  if (!r) return []
  const was = report.pending.value ? null : earlier.data.value?.data // never a new period beside the last one
  const decided = (x?: Report['totals']) => (x ? x.confirmed + x.cancelled : 0)
  return [
    { id: 'rate', label: t('confirmationReport.rate'), value: pct(r.confirmation_rate), hint: t('confirmationReport.rateOf', { c: num(r.totals.confirmed), n: num(r.totals.confirmed + r.totals.cancelled) }, r.totals.confirmed + r.totals.cancelled), delta: points(pointsDelta(r.confirmation_rate, was?.confirmation_rate, false, [decided(r.totals), decided(was?.totals)])) },
    { id: 'median', label: t('confirmationReport.median'), value: minutes(r.time_to_confirm.median_minutes), hint: t('confirmationReport.p90', { v: minutes(r.time_to_confirm.p90_minutes) }) },
    { id: 'hour', label: t('confirmationReport.withinHour'), value: pct(r.time_to_confirm.within_hour_share), hint: t('confirmationReport.ofTimed'), delta: points(pointsDelta(r.time_to_confirm.within_hour_share, was?.time_to_confirm.within_hour_share, false, [r.totals.confirmed, was?.totals.confirmed ?? 0])) },
    { id: 'open', label: t('confirmationReport.open'), value: r.totals.open, ...(enabled('orders') && can('orders.orders.view') ? { link: { to: '/confirmations', label: t('confirmationReport.openBoard') } } : { hint: t('confirmationReport.placed', { n: num(r.totals.placed) }, r.totals.placed) }) },
  ]
})
const confirmed = computed(() => Object.values(data.value?.by_channel ?? {}).reduce((a, b) => a + b, 0))
const channels = computed<ReportBar[]>(() => Object.entries(data.value?.by_channel ?? {}).sort((a, b) => b[1] - a[1]).map(([k, n]) => ({ key: k, label: t(`confirmationReport.channels.${k}`, k), value: n, display: num(n), hint: pct(shareOf(n, confirmed.value)) })))
const alone = computed(() => shareOf(data.value?.by_channel.whatsapp ?? 0, confirmed.value))
// an order the store cancelled before Trik saw it has no reason on record: it is still one of the cancelled
const cancelled = computed(() => Math.max(data.value?.totals.cancelled ?? 0, (data.value?.cancellation_reasons ?? []).reduce((a, r) => a + r.count, 0)))
const byReason = computed(() => {
  const list = (data.value?.cancellation_reasons ?? []).map((r) => ({ ...r }))
  const rest = cancelled.value - list.reduce((a, r) => a + r.count, 0)
  const unknown = list.find((r) => r.code === 'unspecified')
  if (unknown) unknown.count += rest
  else if (rest > 0) list.push({ code: 'unspecified', count: rest })
  return list
})
const reasons = computed(() => [...byReason.value].sort((a, b) => b.count - a.count).map((r) => ({ id: r.code as string, label: t(`cancelReasons.${r.code}`), n: r.count, count: num(r.count), share: pct(shareOf(r.count, cancelled.value)) })))
const columns = computed(() => [
  { id: 'label', label: t('confirmationReport.reason') },
  { id: 'count', label: t('reports.dash.orders'), numeric: true },
  { id: 'share', label: t('reports.share'), numeric: true },
  { id: 'bar', label: t('reports.share'), hideLabel: true, class: 'w-52 max-lg:hidden' },
])
const chart = computed(() => (data.value ? everyDay(data.value, data.value.daily, (d) => d.date) : []).map(({ date, row: d }) => ({ date, values: d ? [d.confirmed, d.cancelled, Math.max(0, d.placed - d.confirmed - d.cancelled)] : [0, 0, 0] })))
const series = computed(() => [{ id: 'confirmed', label: t('confirmationReport.legend.confirmed'), fill: 'success' as const }, { id: 'cancelled', label: t('confirmationReport.legend.cancelled'), fill: 'danger' as const }, { id: 'open', label: t('confirmationReport.legend.open'), fill: 'muted' as const }])
</script>

<template>
  <ReportsFrame report="confirmation" comparable :zone="data?.timezone" :sub="t('confirmationReport.sub')" help="results">
    <ReportBody :report="report">
      <template v-if="data">
        <UiCard v-if="!data.totals.placed">
          <UiEmptyState variant="filtered" icon="results" :title="t('confirmationReport.empty')" :body="t('confirmationReport.emptyBody')">
            <UiButton v-if="days < 90" variant="secondary" size="sm" @click="last90">{{ t('reports.range.90d') }}</UiButton>
          </UiEmptyState>
        </UiCard>
        <div v-else class="space-y-4">
          <ReportKpis :items="kpis" :label="t('confirmationReport.title')">
            <template #help-median><UiHelp :title="t('confirmationReport.median')" :text="t('confirmationReport.medianHint')" :href="helpUrl('results', locale)" /></template>
          </ReportKpis>
          <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,2.15fr)_minmax(0,1fr)]">
            <ReportChart :title="t('confirmationReport.daily')" :sub="t('confirmationReport.dailySub')" :label="t('confirmationReport.dailyLabel')" :days="chart" :series="series" :format="(v) => num(v)" />
            <UiCard :title="t('confirmationReport.byWhom')">
              <ReportBars :items="channels" :max="confirmed" :empty="t('confirmationReport.none')" />
              <p v-if="alone" class="mt-4 text-caption text-muted">{{ t('confirmationReport.alone', { p: pct(alone, 0) }) }} <NuxtLink v-if="enabled('reports')" to="/reports/agents" class="text-indigo hover:underline">{{ t('confirmationReport.whoOnTeam') }}</NuxtLink></p>
            </UiCard>
            <UiCard :title="t('confirmationReport.whyCancelled')" flush class="overflow-hidden">
              <p v-if="!cancelled" class="px-4 py-3 text-muted">{{ t('confirmationReport.none') }}</p>
              <div v-else-if="phone" class="px-4">
                <ReportRows :label="t('confirmationReport.whyCancelled')" :rows="[...reasons.map((r) => ({ id: r.id, title: r.label, end: r.count, endNote: r.share })), { id: 'all', title: t('confirmationReport.allCancelled'), end: num(cancelled), endNote: t('reports.ofPlaced', { p: pct(shareOf(cancelled, data.totals.placed)) }) }]" />
              </div>
              <UiTable v-else class="!rounded-none !border-0 [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t('confirmationReport.whyCancelled')" :columns="columns" :rows="[...reasons, { id: 'all', label: t('confirmationReport.allCancelled'), n: 0, count: num(cancelled), share: t('reports.ofPlaced', { p: pct(shareOf(cancelled, data.totals.placed)) }) }]">
                <template #cell-bar="{ row }"><span v-if="row.id !== 'all'" class="block h-1.5 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-pill bg-danger" :style="{ width: `${(row.n / Math.max(1, reasons[0]?.n ?? 1)) * 100}%` }" /></span><template v-else>{{ ' ' }}</template></template>
              </UiTable>
            </UiCard>
          </div>
        </div>
      </template>
    </ReportBody>
  </ReportsFrame>
</template>
