<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { ReportBar } from '../../components/ReportBars.vue'
import { formatLocalEstimate, formatUsd, numberLabel, type CostTotals } from '../../utils/reports'

/**
 * What WhatsApp messages cost (#145): by day, by kind of message, by number, by who sent them and by the customer's
 * country. Amounts are USD from Meta's price list (Meta bills in USD); the pounds are an estimate and say so.
 */
type Report = components['schemas']['CostReport']
type Rate = components['schemas']['MessageCostRate']

const { t, locale } = useI18n()
const session = useSessionStore()
const { range, key } = useReportRange()
const { byId } = useWhatsAppNumbers()

const { data, status, error, refresh } = useAsyncData(
  () => `report-costs:${session.workspaceId}`,
  async (): Promise<Report> => (await call(useApi().GET('/analytics/costs', { params: { ...inWorkspace(), query: { ...range.value } } }))).data,
  { watch: [() => session.workspaceId, key] },
)
// Meta's price list, for "where do these numbers come from". The report works without it.
const { data: rates } = useAsyncData(
  () => `cost-rates:${session.workspaceId}`,
  async (): Promise<Rate[]> => {
    try {
      return (await call(useApi().GET('/message-costs/rates', { params: inWorkspace() }))).data
    } catch {
      return []
    }
  },
  { watch: [() => session.workspaceId], default: () => [] as Rate[] },
)
const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const num = (n?: number | null) => formatNumber(n, locale.value)
const usd = (micros?: number | null) => formatUsd(micros, locale.value)
const bars = (list: (CostTotals & { key: string })[], label: (k: string) => string): ReportBar[] =>
  [...list].sort((a, b) => b.cost_micros - a.cost_micros || b.messages - a.messages).map((b) => ({ key: b.key, label: label(b.key), value: b.cost_micros, display: usd(b.cost_micros), hint: t('costs.report.messagesShort', { n: num(b.messages) }) }))
const byCategory = computed(() => bars(data.value?.by_category ?? [], (k) => t(`costs.category.${k}`, k)))
const byNumber = computed(() => bars(data.value?.by_number ?? [], (k) => numberLabel(byId(k)) ?? t('costs.meter.number')))
const bySource = computed(() => bars(data.value?.by_source ?? [], (k) => t(`costs.source.${k}`, k)))
const byMarket = computed(() => bars(data.value?.by_market ?? [], (k) => t(`costs.market.${k}`, k)))
const days = computed(() => (data.value?.daily ?? []).map((d) => ({ date: d.date, value: d.cost_micros, display: usd(d.cost_micros) })))
const dayColumns = computed<TableColumn[]>(() => [
  { id: 'date', label: t('costs.report.day'), primary: true, class: 'whitespace-nowrap' },
  { id: 'messages', label: t('costs.report.messages'), numeric: true },
  { id: 'billable', label: t('costs.report.billable'), numeric: true },
  { id: 'free', label: t('costs.report.free'), numeric: true },
  { id: 'cost', label: t('costs.report.cost'), numeric: true },
])
const dayRows = computed(() => [...(data.value?.daily ?? [])].reverse().filter((d) => d.messages > 0).slice(0, 31).map((d) => ({
  id: d.date, date: formatDate(`${d.date}T12:00:00`, locale.value, 'medium'), messages: num(d.messages), billable: num(d.billable), free: num(d.free), cost: usd(d.cost_micros),
})))
const MARKETS = ['egypt', 'saudi_arabia', 'uae', 'rest_of_middle_east', 'other'] as const
const CATEGORIES = ['marketing', 'utility', 'authentication', 'service'] as const
const rateOf = (market: string, category: string) => rates.value.find((r) => r.market === market && r.category === category)?.rate_micros
const rateColumns = computed<TableColumn[]>(() => [{ id: 'market', label: t('costs.report.market'), primary: true }, ...CATEGORIES.map((c) => ({ id: c, label: t(`costs.category.${c}`), numeric: true }))])
const rateRows = computed(() => MARKETS.filter((m) => rates.value.some((r) => r.market === m)).map((m) => ({ id: m, market: t(`costs.market.${m}`), ...Object.fromEntries(CATEGORIES.map((c) => [c, usd(rateOf(m, c))])) })))
</script>

<template>
  <ReportsFrame report="costs" help="costs-and-budget">
    <template #actions>
      <UiButton variant="ghost" to="/settings/message-costs">{{ t('costs.report.budget') }}<UiIcon name="chevronRight" :size="16" /></UiButton>
    </template>

    <div v-if="status === 'pending' && !data" aria-busy="true">
      <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4"><UiStat v-for="k in ['cost', 'messages', 'billable', 'free']" :key="k" :label="t(`costs.report.${k}`)" loading /></div>
      <UiSkeleton class="mt-6 h-60 w-full !rounded-card" />
    </div>
    <UiErrorState
      v-else-if="status === 'error'"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <template v-else-if="data">
      <UiCard v-if="!data.totals.messages">
        <UiEmptyState variant="filtered" icon="results" :title="t('reports.empty.title')" :body="t('reports.empty.costs')" />
      </UiCard>
      <template v-else>
        <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4" :class="{ 'opacity-60': status === 'pending' }">
          <UiStat :label="t('costs.report.cost')" :value="usd(data.totals.cost_micros)" :hint="t('costs.estimate', { amount: formatLocalEstimate(data.local_estimate, locale) })">
            <template #help><UiHelp :title="t('costs.report.cost')" :text="t('costs.report.costHelp', { rate: num(data.local_estimate.rate_per_usd) })" :href="helpUrl('costs-and-budget', locale)" /></template>
          </UiStat>
          <UiStat :label="t('costs.report.messages')" :value="num(data.totals.messages)" :hint="t('costs.report.messagesHint')" />
          <UiStat :label="t('costs.report.billable')" :value="num(data.totals.billable)" />
          <UiStat :label="t('costs.report.free')" :value="num(data.totals.free)" :hint="t('costs.report.freeHint')">
            <template #help><UiHelp :title="t('costs.report.free')" :text="t('costs.report.freeHelp')" :href="helpUrl('cost-free', locale)" /></template>
          </UiStat>
        </div>

        <UiCard class="mt-6" :title="t('costs.report.daily')" :class="{ 'opacity-60': status === 'pending' }">
          <ReportDays :days="days" :label="t('costs.report.dailyLabel', { total: usd(data.totals.cost_micros) })" />
        </UiCard>

        <div class="mt-6 grid gap-6 md:grid-cols-2" :class="{ 'opacity-60': status === 'pending' }">
          <UiCard :title="t('costs.report.byCategory')"><ReportBars :items="byCategory" :empty="t('costs.report.none')" /></UiCard>
          <UiCard :title="t('costs.report.bySource')"><ReportBars :items="bySource" :empty="t('costs.report.none')" /></UiCard>
          <UiCard :title="t('costs.report.byNumber')"><ReportBars :items="byNumber" :empty="t('costs.report.none')" /></UiCard>
          <UiCard :title="t('costs.report.byMarket')"><ReportBars :items="byMarket" :empty="t('costs.report.none')" /></UiCard>
        </div>

        <UiCard class="mt-6 min-w-0 overflow-hidden" flush :title="t('costs.report.days')">
          <UiTable class="!rounded-none !border-0" :caption="t('costs.report.days')" :columns="dayColumns" :rows="dayRows" density="compact" stack />
        </UiCard>
      </template>

      <!-- where the numbers come from: said once, plainly -->
      <UiAlert tone="info" class="mt-6" :title="t('costs.report.sourceTitle')">
        {{ t('costs.report.sourceBody', { rate: num(data.local_estimate.rate_per_usd), zone: data.timezone }) }}
      </UiAlert>
      <UiCard v-if="rateRows.length" class="mt-6 min-w-0 overflow-hidden" flush :title="t('costs.report.rates')" :description="t('costs.report.ratesSub')">
        <UiTable class="!rounded-none !border-0" :caption="t('costs.report.rates')" :columns="rateColumns" :rows="rateRows" density="compact" stack />
      </UiCard>
    </template>
  </ReportsFrame>
</template>
