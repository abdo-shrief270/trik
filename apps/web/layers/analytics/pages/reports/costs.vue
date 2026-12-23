<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportBar } from '../../components/ReportBars.vue'
import type { ReportKpi } from '../../components/ReportKpis.vue'
import { everyDay } from '../../utils/charts'
import { formatLocalEstimate, formatUsd, numberLabel, type CostTotals } from '../../utils/reports'

/**
 * What WhatsApp messages cost (W23, #145): by day, by kind of message, by number, by who sent them and by the customer's
 * country. Amounts are USD from Meta's price list (Meta bills in USD); the pounds are an estimate and say so.
 */
type Report = components['schemas']['CostReport']

const { t, num, day, locale } = useReportText()
const { range, key, days, last90 } = useReportRange()
const { byId } = useWhatsAppNumbers()
const phone = usePhone()

const report = useReport<Report>('costs', () => useApi().GET('/analytics/costs', { params: { ...inWorkspace(), query: { ...range.value } } }), [key])
const { data } = report
// Meta's price list, for "where do these numbers come from". The report works without it.
const list = useReportExtra('cost-rates', () => true, () => useApi().GET('/message-costs/rates', { params: inWorkspace() }))
const rates = computed(() => list.data.value?.data ?? [])

const usd = (micros?: number | null) => formatUsd(micros, locale.value)
const messages = (n: number) => t('costs.report.messagesShort', { n: num(n) }, n)
const bars = (rows: (CostTotals & { key: string })[], label: (k: string) => string, note?: (b: CostTotals & { key: string }) => string | undefined): ReportBar[] =>
  [...rows].sort((a, b) => b.cost_micros - a.cost_micros || b.messages - a.messages).map((b) => ({ key: b.key, label: label(b.key), value: b.cost_micros, display: usd(b.cost_micros), hint: messages(b.messages), note: note?.(b) }))
const CATEGORIES = ['marketing', 'utility', 'authentication', 'service'] as const
const kinds = computed(() => ({
  category: bars(data.value?.by_category ?? [], (k) => t(`costs.category.${k}`, k), (b) => ((CATEGORIES as readonly string[]).includes(b.key) ? t(`reports.costs.what.${b.key}`) : undefined)),
  source: bars(data.value?.by_source ?? [], (k) => t(`costs.source.${k}`, k)),
  number: bars(data.value?.by_number ?? [], (k) => numberLabel(byId(k)) ?? t('costs.meter.number')),
  market: bars(data.value?.by_market ?? [], (k) => t(`costs.market.${k}`, k), (b) => (b.messages > 0 && !b.billable ? t('reports.costs.freeOnly') : undefined)),
}))
type Kind = 'category' | 'number' | 'source' | 'market'
const TITLES: Record<Kind, string> = { category: 'costs.report.byCategory', source: 'costs.report.bySource', number: 'costs.report.byNumber', market: 'costs.report.byMarket' }
const kind = ref<string>('category')
const kindOptions = computed(() => (['category', 'number', 'source', 'market'] as const).map((k) => ({ value: k as string, label: t(`reports.costs.by.${k}`) })))

const kpis = computed<ReportKpi[]>(() => {
  const r = data.value
  if (!r) return []
  const paid = r.by_category.filter((c) => c.billable > 0).sort((a, b) => b.billable - a.billable).map((c) => `${t(`costs.category.${c.key}`, c.key)} ${num(c.billable)}`).join(' · ')
  return [
    { id: 'cost', label: t('costs.report.cost'), value: usd(r.totals.cost_micros), hint: t('reports.costs.about', { amount: formatLocalEstimate(r.local_estimate, locale.value), rate: num(r.local_estimate.rate_per_usd, 2) }) },
    { id: 'messages', label: t('costs.report.messages'), value: r.totals.messages, hint: t('costs.report.messagesHint') },
    { id: 'billable', label: t('costs.report.billable'), value: r.totals.billable, hint: paid || undefined },
    { id: 'free', label: t('costs.report.free'), value: r.totals.free, hint: t('costs.report.freeHint') },
  ]
})
const chart = computed(() => (data.value ? everyDay(data.value, data.value.daily, (d) => d.date) : []).map(({ date, row }) => ({ date, values: [row?.cost_micros ?? 0] })))
const all = ref(false)
watch(key, () => (all.value = false))
const busy = computed(() => [...(data.value?.daily ?? [])].reverse().filter((d) => d.messages > 0))
const dayRows = computed(() => (all.value ? busy.value : busy.value.slice(0, 7)).map((d) => ({ id: d.date, date: day(d.date), messages: num(d.messages), billable: num(d.billable), free: num(d.free), cost: usd(d.cost_micros) })))
const dayColumns = computed(() => [
  { id: 'date', label: t('costs.report.day'), class: 'whitespace-nowrap' },
  { id: 'messages', label: t('reports.costs.delivered'), numeric: true },
  { id: 'billable', label: t('reports.costs.paid'), numeric: true },
  { id: 'free', label: t('reports.costs.free'), numeric: true },
  { id: 'cost', label: t('reports.campaigns.cost'), numeric: true },
])
const MARKETS = ['egypt', 'saudi_arabia', 'uae', 'rest_of_middle_east', 'other'] as const
const price = (micros?: number) => (micros === undefined ? '–' : micros === 0 ? t('reports.costs.freeWord') : num(micros / 1_000_000, 4))
const rateColumns = computed(() => [{ id: 'market', label: t('costs.report.market') }, ...CATEGORIES.map((c) => ({ id: c as string, label: t(`reports.costs.kind.${c}`), numeric: true }))])
const rateRows = computed(() => MARKETS.filter((m) => rates.value.some((r) => r.market === m)).map((m) => ({ id: m as string, market: t(`costs.market.${m}`), ...Object.fromEntries(CATEGORIES.map((c) => [c, price(rates.value.find((r) => r.market === m && r.category === c)?.rate_micros)])) })))
</script>

<template>
  <ReportsFrame report="costs" help="costs-and-budget" :sub="t('reports.sub.costs')" export-as="costs">
    <ReportBody :report="report">
      <template v-if="data">
        <div class="space-y-4">
          <UiCard v-if="!data.totals.messages">
            <UiEmptyState variant="filtered" icon="results" :title="t('reports.empty.title')" :body="t('reports.empty.costs')"><UiButton v-if="days < 90" variant="secondary" size="sm" @click="last90">{{ t('reports.range.90d') }}</UiButton></UiEmptyState>
          </UiCard>
          <ReportKpis v-else :items="kpis" :label="t('reports.tabs.costs')">
            <template #help-cost><UiHelp :title="t('costs.report.cost')" :text="t('costs.report.costHelp', { rate: num(data.local_estimate.rate_per_usd, 2) })" :href="helpUrl('costs-and-budget', locale)" /></template>
            <template #help-free><UiHelp :title="t('costs.report.free')" :text="t('costs.report.freeHelp')" :href="helpUrl('cost-free', locale)" /></template>
          </ReportKpis>
          <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,2.15fr)_minmax(0,1fr)]">
            <ReportChart v-if="data.totals.messages" :title="t('costs.report.daily')" :sub="t('reports.costs.inUsd')" :label="t('costs.report.dailyLabel', { total: usd(data.totals.cost_micros) })" :days="chart" :series="[{ id: 'cost', label: t('costs.report.cost'), fill: 'indigo' }]" :format="usd" :axis="(v) => num(v / 1_000_000, 2)" peak />
            <BudgetCard :class="{ 'lg:col-start-2': data.totals.messages }" />
          </div>
          <template v-if="data.totals.messages">
            <UiCard v-if="phone" :title="t('reports.costs.where')">
              <UiSegmented v-model="kind" block size="sm" class="mb-4 [&>button]:h-10 [&>button]:px-1" :label="t('reports.costs.where')" :options="kindOptions" />
              <ReportBars :items="kinds[kind as Kind]" :empty="t('costs.report.none')" />
            </UiCard>
            <div v-else class="gap-4 lg:columns-2 [&>*]:mb-4 [&>*]:break-inside-avoid">
              <UiCard v-for="k in (['category', 'number', 'source', 'market'] as const)" :key="k" :title="t(TITLES[k])"><ReportBars :items="kinds[k]" :empty="t('costs.report.none')" /></UiCard>
            </div>
          </template>
          <div class="grid items-start gap-4 lg:grid-cols-2">
            <UiCard v-if="busy.length" class="min-w-0 overflow-hidden" flush :title="t('costs.report.days')">
              <div v-if="phone" class="px-4"><ReportRows :label="t('costs.report.days')" :rows="dayRows.map((d) => ({ id: d.id, title: d.date, sub: t('reports.costs.dayLine', { n: d.messages, paid: d.billable }), end: d.cost }))" /></div>
              <UiTable v-else class="!rounded-none !border-0" :caption="t('costs.report.days')" :columns="dayColumns" :rows="dayRows" />
              <div v-if="busy.length > 7" class="border-t border-line px-4 py-2"><UiButton size="sm" :variant="phone ? 'secondary' : 'ghost'" :block="phone" :class="phone ? '' : '!text-indigo'" @click="all = !all">{{ all ? t('reports.costs.fewerDays') : t('reports.costs.allDays', { n: num(busy.length) }) }}</UiButton></div>
            </UiCard>
            <UiCard v-if="rateRows.length" class="min-w-0 overflow-hidden" flush :title="t('costs.report.rates')">
              <UiTable class="!rounded-none !border-0 max-md:text-caption max-md:[&_td]:px-2 max-md:[&_th]:px-2 max-md:[&_th]:whitespace-normal" :caption="t('costs.report.rates')" :columns="rateColumns" :rows="rateRows" />
              <p class="border-t border-line px-4 py-2.5 text-caption text-muted">{{ t('costs.report.ratesSub') }} {{ t('costs.report.sourceBody', { rate: num(data.local_estimate.rate_per_usd, 2), zone: data.timezone }) }}</p>
            </UiCard>
          </div>
        </div>
      </template>
    </ReportBody>
  </ReportsFrame>
</template>
