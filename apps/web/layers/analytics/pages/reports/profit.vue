<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from '../../components/ReportFacts.vue'
import type { ReportKpi } from '../../components/ReportKpis.vue'
import { courierPlaces, everyDay, heatStep, MIN_FINISHED, MIN_SAMPLE, pointsDelta, relativeDelta, type CourierRow } from '../../utils/charts'
import { barWidth, profitBefore, profitKnown, shareOf } from '../../utils/reports'
import { courierName } from '../../utils/couriers'

/**
 * Profit (W20, #223): what is left after products, shipping, ads, messages and fees, by day and by product, beside the
 * order funnel and which courier delivers best where. Owners and admins (`profit.finance.read`).
 */
type Report = components['schemas']['ProfitReport']

const { t, num, pct, money, round, points, share, day, count, locale } = useReportText()
const { can } = usePermissions()
const { view, enabled } = useFeatures()
const { range, whole, before, key, days, last90 } = useReportRange()
const governorates = useGovernorates()
const phone = usePhone()

const report = useReport<Report>('profit', () => useApi().GET('/analytics/profit', { params: { ...inWorkspace(), query: { ...range.value, by: 'day' } } }), [key])
const { data } = report
const earlier = useReportExtra('profit-before', () => !!before.value, () => useApi().GET('/analytics/profit', { params: { ...inWorkspace(), query: { ...before.value!, by: 'day' } } }), [key])
const byProduct = useReportExtra('profit-products', () => true, () => useApi().GET('/analytics/profit', { params: { ...inWorkspace(), query: { ...range.value, by: 'product' } } }), [key])
const funnelOn = () => enabled('reports') && can('analytics.reports.view')
const funnel = useReportExtra('profit-funnel', funnelOn, () => useApi().GET('/analytics/funnel', { params: { ...inWorkspace(), query: { ...range.value } } }), [key])
const funnelWas = useReportExtra('profit-funnel-before', () => funnelOn() && !!before.value, () => useApi().GET('/analytics/funnel', { params: { ...inWorkspace(), query: { ...before.value! } } }), [key])
const couriersOn = () => view('couriers') === 'on' && can('couriers.scorecard.view')
const scorecard = useReportExtra('profit-couriers', couriersOn, () => useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { ...range.value, group: 'governorate' } } }), [key])

const cur = computed(() => data.value?.currency ?? 'EGP')
/** Without any product cost the sales are not a profit (profitKnown): a dash, and where to enter the costs. */
const known = computed(() => !data.value || profitKnown(data.value.totals))
const deliveryRate = (n?: { delivered: number; refused: number } | null) => (n ? shareOf(n.delivered, n.delivered + n.refused) : null)
const kpis = computed<ReportKpi[]>(() => {
  const n = data.value?.totals
  if (!n) return []
  const old = report.pending.value // while a new period loads, nothing new stands beside the last numbers
  const was = old ? null : earlier.data.value?.data.totals
  // amounts are compared over the days that are over: today's half day is not a bad day
  const over = (f: (g: Report['totals']) => number) => (data.value?.groups ?? []).filter((g) => !!whole.value && g.key <= whole.value.to).reduce((a, g) => a + f(g), 0)
  const conf = funnel.data.value?.data.rates.confirmed
  const [stages, stagesWas] = [funnel.data.value?.data.stages, old ? null : funnelWas.data.value?.data.stages]
  const decided = (s?: { confirmed: number; cancelled: number } | null) => (s ? s.confirmed + s.cancelled : 0)
  const reached = (s?: { delivered: number; refused: number } | null) => (s ? s.delivered + s.refused : 0)
  return [
    known.value ? { id: 'profit', label: t('reports.profit.net'), value: round(n.profit, cur.value), tone: n.profit < 0 ? 'danger' : 'default', delta: share(relativeDelta(over((g) => g.profit), profitBefore(was))), hint: n.margin == null ? undefined : t('reports.line.margin', { p: pct(n.margin) }) } : { id: 'profit', label: t('reports.profit.net'), value: '–', hint: t('orders.noCosts') },
    { id: 'orders', label: t('reports.dash.orders'), value: n.orders, delta: share(relativeDelta(over((g) => g.orders), was?.orders, false, MIN_SAMPLE)) },
    ...(funnelOn() ? [{ id: 'conf', label: t('confirmationReport.rate'), value: pct(conf), delta: points(pointsDelta(conf, old ? null : funnelWas.data.value?.data.rates.confirmed, false, [decided(stages), decided(stagesWas)])) }] : []),
    { id: 'delivery', label: t('reports.profit.deliveryRate'), value: pct(deliveryRate(n)), delta: points(pointsDelta(deliveryRate(n), deliveryRate(was), false, [reached(n), reached(was)])) },
    { id: 'returns', label: t('reports.profit.returns'), value: round(n.return_cost, cur.value), delta: share(relativeDelta(over((g) => g.return_cost), was && was.refused >= MIN_SAMPLE ? was.return_cost : null, true)), hint: count('refused', n.refused) },
  ]
})
const chart = computed(() => (data.value ? everyDay(data.value, data.value.groups, (g) => g.key) : []).map(({ date, row }) => ({ date, values: row ? [row.profit] : [] })))
const compact = (minor: number) => { const v = minorToMajor(minor, cur.value); return Math.abs(v) >= 1000 ? t('reports.chart.thousand', { n: num(v / 1000, 1) }) : num(v) }
const best = computed(() => [...(data.value?.groups ?? [])].sort((a, b) => b.profit - a.profit)[0] ?? null)
const steps = computed(() => {
  const s = funnel.data.value?.data.stages
  if (!s) return []
  const ids = ['placed', 'confirmed', 'shipped', 'delivered'] as const
  return ids.map((id, i) => ({ id, n: s[id], width: barWidth(s[id], s.placed), rate: i ? shareOf(s[id], s[ids[i - 1]!]) : null }))
})
/** Where the money went, from revenue down to profit: every cost the API counts, so the headline can be checked. */
const costs = computed<ReportFact[]>(() => {
  const n = data.value?.totals
  if (!n) return []
  const parts = [['product', n.product_cost], ['shipping', n.shipping_cost], ['return', n.return_cost], ['ads', n.ad_cost], ['messages', n.message_cost], ['fees', n.cod_fee + n.payment_fee], ['idle', n.unallocated_cost]] as const
  return [{ id: 'revenue', label: t(n.open ? 'reports.profit.revenueOpen' : 'reports.profit.revenue'), value: money(n.revenue, cur.value) }, ...parts.filter(([, v]) => v !== 0).map(([id, v]) => ({ id, label: t(`reports.profit.cost.${id}`), value: money(-v, cur.value) })), { id: 'net', label: t('reports.profit.net'), ...(known.value ? { value: money(n.profit, cur.value), tone: n.profit < 0 ? 'danger' as const : 'success' as const } : { value: '–' }) }]
})

const products = computed(() => [...(byProduct.data.value?.data.groups ?? [])].sort((a, b) => b.profit - a.profit).map((g) => ({ id: g.key, name: g.label ?? (g.key === '-' ? t('reports.profit.noSku') : g.key), delivered: num(g.delivered), net: g.profit, known: profitKnown(g), ads: g.ad_cost })))
const { shown: topProducts, left, more } = useMore(() => products.value, 5, () => key.value)
const loser = computed(() => products.value.filter((p) => p.known && p.net < 0).sort((a, b) => a.net - b.net)[0] ?? null)

const places = computed(() => courierPlaces((scorecard.data.value?.data ?? []) as CourierRow[]).filter((p) => p.governorate))
const { shown: zones, left: zonesLeft, more: moreZones } = useMore(() => places.value, 6, () => key.value)
const providers = computed(() => {
  const n = new Map<string, number>()
  for (const p of places.value) for (const c of Object.values(p.cells)) n.set(c.provider, (n.get(c.provider) ?? 0) + c.shipments)
  return [...n].sort((a, b) => b[1] - a[1]).slice(0, 5).map(([k]) => k)
})
/** A colour is a verdict: a cell gets one from this many finished parcels. */
const sure = (c?: CourierRow) => c?.delivery_rate != null && c.delivered + c.refused >= MIN_SAMPLE
const HEAT = ['bg-indigo/8', 'bg-indigo/20', 'bg-indigo/35', 'bg-indigo/55', 'bg-indigo text-white'] as const
const legend = ['<70', '70–74', '75–79', '80–84', '≥85']
</script>

<template>
  <ReportsFrame report="profit" comparable :sub="t('reports.sub.profit')">
    <ReportBody :report="report">
      <template v-if="data">
        <UiCard v-if="!data.totals.orders && !data.totals.ad_cost && !data.totals.message_cost">
          <UiEmptyState variant="filtered" icon="results" :title="t('reports.empty.title')" :body="t('reports.empty.orders')"><UiButton v-if="days < 90" variant="secondary" size="sm" @click="last90">{{ t('reports.range.90d') }}</UiButton></UiEmptyState>
        </UiCard>
        <div v-else class="space-y-4">
          <ReportKpis :items="kpis" :label="t('reports.tabs.profit')">
            <template #help-returns><UiHelp :title="t('reports.profit.returns')" :text="t('reports.profit.returnsHelp')" /></template>
          </ReportKpis>
          <UiAlert v-if="!known" tone="info">{{ t('orders.noCosts') }}<template v-if="can('profit.costs.manage')" #action><UiButton size="sm" variant="secondary" to="/settings/message-costs/products">{{ t('orders.addCosts') }}</UiButton></template></UiAlert>
          <UiAlert v-else-if="data.totals.estimated_orders" tone="info">{{ t(`reports.profit.estimated.${pluralForm(data.totals.estimated_orders, locale)}`, { n: num(data.totals.estimated_orders) }) }}</UiAlert>

          <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,2.15fr)_minmax(0,1fr)]">
            <div class="min-w-0 space-y-4">
              <ReportChart v-if="known" :title="t('reports.profit.perDay')" :sub="t('reports.profit.perDaySub', { currency: currencyLabel(cur, locale) })" :label="t('reports.profit.chartLabel', { total: money(data.totals.profit, cur) })" :days="chart" :series="[{ id: 'profit', label: t('reports.profit.net'), fill: 'indigo' }]" :format="(v) => money(v, cur)" :axis="compact" peak />
              <p v-if="known && phone && best && best.profit > 0" class="!mt-2 text-caption text-muted">{{ t('reports.profit.best', { day: day(best.key) }) }} <bdi class="font-semibold text-ink">{{ money(best.profit, cur) }}</bdi></p>

              <UiCard v-if="zones.length" flush class="overflow-hidden" :title="t('reports.profit.heat')">
                <template #actions><ul class="flex flex-wrap gap-x-2.5 text-caption text-muted max-md:hidden" dir="ltr" :aria-label="t('reports.profit.heatKey')"><li v-for="(l, i) in legend" :key="l" class="inline-flex items-center gap-1"><span class="h-2.5 w-3.5 rounded-[2px]" :class="HEAT[i]" aria-hidden="true" />{{ l }}%</li></ul></template>
                <ul v-if="phone" class="divide-y divide-line-soft px-4">
                  <li v-for="p in zones" :key="p.key" class="flex items-center justify-between gap-3 py-2"><bdi>{{ governorates.nameOf(p.governorate) }}</bdi><span v-if="p.best" class="flex items-center gap-2 text-caption text-muted">{{ courierName(p.best.provider) }}<UiChip tone="ok">{{ pct(p.best.rate, 0) }}</UiChip></span><span v-else class="text-caption text-muted">{{ t(`reports.couriers.unclear.${p.unclear}`) }}</span></li>
                </ul>
                <div v-else class="relative overflow-x-auto">
                  <table class="w-full border-collapse">
                    <caption class="sr-only">{{ t('reports.profit.heat') }}</caption>
                    <thead><tr class="text-caption text-muted"><th scope="col" class="border-b border-line bg-surface-page px-4 py-2 text-start font-medium">{{ t('reports.funnel.by.governorate') }}</th><th v-for="c in providers" :key="c" scope="col" class="border-b border-line bg-surface-page px-3 py-2 text-end font-medium">{{ courierName(c) }}</th></tr></thead>
                    <tbody>
                      <tr v-for="p in zones" :key="p.key">
                        <th scope="row" class="border-b border-line-soft px-4 py-2.5 text-start font-normal"><bdi>{{ governorates.nameOf(p.governorate) }}</bdi></th>
                        <td v-for="c in providers" :key="c" class="border-2 border-surface px-3 py-2.5 text-end tabular-nums" :class="sure(p.cells[c]) ? HEAT[heatStep(p.cells[c]!.delivery_rate!)] : 'text-muted'" :title="p.cells[c] ? count('parcels', p.cells[c]!.shipments) : undefined">
                          <span v-if="p.best?.provider === c" class="inline-flex items-center gap-1 font-semibold"><UiIcon name="check" :size="14" :label="t('reports.couriers.bestHere')" /><bdi>{{ pct(p.cells[c]?.delivery_rate, 0) }}</bdi></span>
                          <bdi v-else>{{ pct(p.cells[c]?.delivery_rate, 0) }}</bdi>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-line px-4 py-2 text-caption text-muted"><p class="flex-1 basis-60">{{ t('reports.profit.heatNote', { n: num(MIN_SAMPLE), best: num(MIN_FINISHED) }) }}</p><UiButton v-if="zonesLeft" size="sm" variant="ghost" class="!text-indigo" @click="moreZones">{{ t('reports.more', { n: num(zonesLeft) }) }}</UiButton><NuxtLink to="/reports/couriers" class="relative text-indigo hit-44 hover:underline">{{ t('reports.profit.allCouriers') }}</NuxtLink></div>
              </UiCard>
            </div>

            <div class="min-w-0 gap-4 max-md:space-y-4 md:max-xl:columns-2 xl:space-y-4 md:max-xl:[&>*]:mb-4 md:max-xl:[&>*]:break-inside-avoid">
              <UiCard v-if="steps.length" :title="t('reports.profit.funnel')">
                <ul class="space-y-3">
                  <li v-for="s in steps" :key="s.id" class="grid grid-cols-[6.5rem_minmax(0,1fr)_3.5rem_3rem] items-center gap-2">
                    <span class="truncate">{{ t(`reports.funnel.stage.${s.id}`) }}</span>
                    <span class="h-[18px] overflow-hidden rounded-chip bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-chip bg-indigo" :style="{ width: `${s.width}%` }" /></span>
                    <span class="text-end font-semibold tabular-nums">{{ num(s.n) }}</span><span class="text-end text-caption text-muted tabular-nums"><bdi v-if="s.rate !== null">{{ pct(s.rate, 0) }}</bdi></span>
                  </li>
                </ul>
                <p class="mt-3 text-caption text-muted">{{ t('reports.profit.stepRate') }}</p>
              </UiCard>
              <UiCard :title="t('reports.profit.where')"><ReportFacts :items="costs" /></UiCard>
              <UiCard v-if="products.length" flush class="overflow-hidden" :title="t('reports.profit.products')">
                <UiTable
                  class="!rounded-none !border-0"
                  :caption="t('reports.profit.products')"
                  :columns="[{ id: 'name', label: t('reports.profit.product') }, { id: 'delivered', label: t('reports.funnel.stage.delivered'), numeric: true }, { id: 'net', label: t('reports.profit.netIn', { currency: currencyLabel(cur, locale) }), numeric: true }]"
                  :rows="topProducts"
                >
                  <template #cell-name="{ row }"><span class="line-clamp-2 break-words" :title="row.name"><bdi>{{ row.name }}</bdi></span></template>
                  <template #cell-net="{ row }"><span v-if="!row.known" class="text-muted" :title="t('orders.noCosts')">–<span class="sr-only"> ({{ t('orders.noCosts') }})</span></span><bdi v-else dir="ltr" class="font-semibold whitespace-nowrap" :class="row.net < 0 ? 'text-danger' : 'text-success'">{{ row.net < 0 ? '−' : '' }}{{ num(minorToMajor(Math.abs(row.net), cur)) }}</bdi></template>
                </UiTable>
                <p v-if="loser" class="flex items-start gap-1.5 border-t border-line px-4 py-2.5 text-caption text-danger"><UiIcon name="alert" :size="14" class="mt-0.5 shrink-0" /><span>{{ t(loser.ads && loser.net + loser.ads >= 0 ? 'reports.profit.losesAfterAds' : 'reports.profit.loses', { name: loser.name }) }}</span></p>
                <ReportMore :left="left" @more="more" />
              </UiCard>
            </div>
          </div>
          <p v-if="data.refreshed_at" class="text-caption text-muted">{{ t('reports.updated', { at: formatDateTime(data.refreshed_at, locale, data.timezone) }) }}</p>
        </div>
      </template>
    </ReportBody>
  </ReportsFrame>
</template>
