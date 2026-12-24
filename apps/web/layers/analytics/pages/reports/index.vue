<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportKpi } from '../../components/ReportKpis.vue'
import type { ReportDeltaText } from '../../composables/useReportText'
import { previousRange } from '../../../ui/utils/daterange'
import { adTotals, amountDelta, courierTotals, MIN_SAMPLE, pointsDelta, relativeDelta } from '../../utils/charts'
import { courierName } from '../../utils/couriers'
import { barWidth, formatUsd, profitBefore, profitKnown, shareOf, wholeDays } from '../../utils/reports'
import { reportTabs, type ReportId } from '../../utils/tabs'

/**
 * The reports overview (W35, #140): how the business is doing today, this week and this month, and one line per report with
 * its number for those days, each one a link to the report behind it. Cash-on-delivery orders, by their status now.
 */
type Dashboard = components['schemas']['AnalyticsDashboard']
type Period = components['schemas']['DashboardPeriod']

const { t, num, pct, money, round, time, day, points, share, amount, delta, count, locale } = useReportText()
const { can, loaded: permsLoaded } = usePermissions()
const { enabled, view } = useFeatures()
const NuxtLink = resolveComponent('NuxtLink') // not in the template: the build leaves the name there as text (a dead link)

// Someone who only sees their own numbers has one report: take them to it.
watchEffect(() => {
  if (permsLoaded.value && !can('analytics.reports.view') && can('analytics.performance.view')) void navigateTo('/reports/agents', { replace: true })
})

// a period picked here is the one the other reports open on
const { dashboard: period, choose } = useReportRange()
const pickPeriod = (key: Period['key']) => choose({ preset: key, from: '', to: '' })
const { lateCount } = useResponseTargets()
const source = ref('')
const report = useReport<Dashboard>('dashboard', () => useApi().GET('/analytics/dashboard', { params: { ...inWorkspace(), query: source.value ? { source: source.value } : {} } }), [source])
const { data } = report
// The stores orders come from, for the filter (only shown when there is more than one).
const bySource = useReportExtra('sources', () => can('analytics.reports.view'), () => useApi().GET('/analytics/funnel', { params: { ...inWorkspace(), query: { by: 'source' } } }))
const sources = computed(() => (bySource.data.value?.data.groups ?? []).map((g) => g.key).filter((k): k is string => !!k))
const sourceOptions = computed(() => [{ value: '', label: t('reports.all') }, ...sources.value.map((s) => ({ value: s, label: t(`reports.sources.${s}`, s) }))])
const periods = computed(() => (['today', '7d', '30d'] as const).map((k) => ({ value: k as string, label: t(`reports.range.${k}`) })))

const cur = computed(() => data.value?.periods.find((p) => p.key === period.value) ?? null)
const usd = (m?: number | null) => formatUsd(m, locale.value)

// One request per report, for the same days and (but for today, which isn't over) the days before. Each only adds to the page.
const range = computed(() => (cur.value ? { from: cur.value.from, to: cur.value.to } : null))
// today is in every period and isn't over: amounts are compared over the days that are, with as many days before them
const whole = computed(() => (range.value ? wholeDays(range.value, range.value.to) : null))
const before = computed(() => (whole.value ? previousRange(whole.value) : null))
/** Orders placed in the period's full days. */
const placedBefore = computed(() => {
  const today = data.value?.periods.find((p) => p.key === 'today')
  return cur.value && today && whole.value ? cur.value.orders.placed - today.orders.placed : null
})
const reached = (s?: { delivered: number; refused: number } | null) => (s ? s.delivered + s.refused : 0)
const settledOrders = (s?: { confirmed: number; cancelled: number } | null) => (s ? s.confirmed + s.cancelled : 0)
const key = computed(() => `${range.value?.from}:${range.value?.to}`)
const shown = computed(() => new Set(reportTabs(can, view).map((x) => x.id)))
const on = (id: ReportId, f: string[] = []) => shown.value.has(id) && f.every((x) => view(x) === 'on')
const q = (r: { from: string; to: string } | null) => ({ ...inWorkspace(), query: { ...r! } })
const funnel = useReportExtra('o-funnel', () => !!range.value && on('funnel'), () => useApi().GET('/analytics/funnel', { params: q(range.value) }), [key])
const funnelWas = useReportExtra('o-funnel-was', () => !!before.value && on('funnel'), () => useApi().GET('/analytics/funnel', { params: q(before.value) }), [key])
const confirmation = useReportExtra('o-confirmation', () => !!range.value && on('confirmation', ['orders']), () => useApi().GET('/analytics/confirmation', { params: q(range.value) }), [key])
const profit = useReportExtra('o-profit', () => !!range.value && on('profit', ['profit']), () => useApi().GET('/analytics/profit', { params: q(range.value) }), [key])
const profitWas = useReportExtra('o-profit-was', () => !!before.value && on('profit', ['profit']), () => useApi().GET('/analytics/profit', { params: q(before.value) }), [key])
const couriers = useReportExtra('o-couriers', () => !!range.value && on('couriers', ['couriers']), () => useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { ...range.value!, group: 'courier' } } }), [key])
const couriersWas = useReportExtra('o-couriers-was', () => !!before.value && on('couriers', ['couriers']), () => useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { ...before.value!, group: 'courier' } } }), [key])
const campaigns = useReportExtra('o-campaigns', () => !!range.value && on('campaigns'), () => useApi().GET('/analytics/campaigns', { params: q(range.value) }), [key])
const ads = useReportExtra('o-ads', () => !!range.value && on('ads', ['profit', 'ad_spend']), () => useApi().GET('/analytics/ads', { params: q(range.value) }), [key])
const adsWas = useReportExtra('o-ads-was', () => !!before.value && on('ads', ['profit', 'ad_spend']), () => useApi().GET('/analytics/ads', { params: q(before.value) }), [key])
const costs = useReportExtra('o-costs', () => !!range.value && on('costs'), () => useApi().GET('/analytics/costs', { params: q(range.value) }), [key])
const costsWas = useReportExtra('o-costs-was', () => !!before.value && on('costs'), () => useApi().GET('/analytics/costs', { params: q(before.value) }), [key])
const pilot = useReportExtra('o-pilot', () => can('analytics.reports.view'), () => useApi().GET('/analytics/pilot', { params: inWorkspace() }))

interface Line { id: ReportId; to: string; title: string; about: string; value: string; note: string; delta: ReportDeltaText | null; spark: number[]; sparkTone: 'indigo' | 'success' | 'warning'; mark?: string; loading: boolean }
const lines = computed<Line[]>(() => reportTabs(can, view).filter((x) => x.id !== 'dashboard').map(({ id, to: path }) => {
  // the report opens on the days of the number that led to it
  const to = id === 'results' || path.startsWith('/reports/agents/') ? path : `${path}?period=${period.value}`
  const base: Line = { id, to, title: t(`reports.tabs.${id}`), about: t(`reports.about.${id}`), value: '–', note: '', delta: null, spark: [], sparkTone: 'indigo', loading: false }
  const p = cur.value
  switch (id) {
    case 'profit': {
      const r = profit.data.value?.data
      if (!r) return { ...base, loading: profit.pending.value }
      if (!profitKnown(r.totals)) return { ...base, note: t('orders.noCosts') }
      return { ...base, value: round(r.totals.profit, r.currency), note: r.totals.margin == null ? '' : t('reports.line.margin', { p: pct(r.totals.margin) }), delta: whole.value ? amount(amountDelta(r.groups.filter((g) => g.key <= whole.value!.to).reduce((n, g) => n + g.profit, 0), profitBefore(profitWas.data.value?.data.totals)), r.currency) : null, spark: r.groups.map((g) => Math.max(0, g.profit)) }
    }
    case 'confirmation': {
      const r = confirmation.data.value?.data
      if (!r) return { ...base, loading: confirmation.pending.value }
      const m = r.time_to_confirm.median_minutes
      return { ...base, value: t('reports.line.confirmed', { p: pct(r.confirmation_rate) }), note: m == null ? '' : t('reports.line.median', { v: time(m * 60) }), delta: points(pointsDelta(r.confirmation_rate, funnelWas.data.value?.data.rates.confirmed, false, [settledOrders(r.totals), settledOrders(funnelWas.data.value?.data.stages)])), spark: r.daily.map((d) => d.confirmed), sparkTone: 'success' }
    }
    case 'funnel': {
      const s = funnel.data.value?.data.stages
      if (!s) return { ...base, loading: funnel.pending.value }
      return { ...base, value: t('reports.line.funnel', { n: num(s.placed), d: num(s.delivered) }), note: t('reports.line.moving', { n: num(Math.max(0, s.shipped - s.delivered - s.refused)) }), delta: source.value ? null : share(relativeDelta(placedBefore.value, funnelWas.data.value?.data.stages.placed, false, MIN_SAMPLE)), spark: (confirmation.data.value?.data.daily ?? []).map((d) => d.placed) }
    }
    case 'couriers': {
      const rows = couriers.data.value?.data
      if (!rows) return { ...base, loading: couriers.pending.value }
      const all = courierTotals(rows)
      const was = courierTotals(couriersWas.data.value?.data ?? [])
      if (all.rate === null) return { ...base, value: count('parcels', all.shipments) }
      return { ...base, value: t('reports.line.delivered', { p: pct(all.rate) }), note: [all.days === null ? '' : t('reports.couriers.days', { n: num(all.days, 1) }, all.days), ...[...rows].sort((a, b) => b.shipments - a.shipments).slice(0, 2).filter((r) => r.delivery_rate != null && reached(r) >= MIN_SAMPLE).map((r) => `${courierName(r.provider)} ${pct(r.delivery_rate)}`)].filter(Boolean).join(' · '), delta: points(pointsDelta(all.rate, was.rate, false, [reached(all), reached(was)])) }
    }
    case 'agents':
      return p ? { ...base, value: t('reports.line.firstReply', { v: time(p.conversations.first_response_avg_seconds) }), note: t('reports.line.chats', { n: num(p.conversations.started), late: num(lateCount(p.conversations.targets_missed)) }, p.conversations.started) } : base
    case 'campaigns': {
      const rows = campaigns.data.value?.data
      if (!rows) return { ...base, loading: campaigns.pending.value }
      const all = campaigns.data.value?.meta.totals // the whole period, not the page
      if (!rows.length || !all) return { ...base, value: t('reports.line.noCampaign') }
      return { ...base, value: t('reports.line.reach', { d: num(all.delivered), r: num(all.read) }), note: all.campaigns === 1 ? rows[0]!.name : count('campaigns', all.campaigns) }
    }
    case 'ads': {
      const r = ads.data.value?.data
      if (!r) return { ...base, loading: ads.pending.value }
      const all = adTotals(r.ads)
      const past = adsWas.data.value?.data ? adTotals(adsWas.data.value.data.ads) : null
      const was = all.complete && past?.complete ? past.roas : null
      return { ...base, value: all.roas === null ? t('reports.ads.noSpend') : t('reports.line.roas', { n: num(all.roas, 2) }), note: [t('reports.line.spent', { v: round(all.spend, r.currency), n: num(all.orders) }, all.orders), all.complete ? '' : t('reports.ads.incomplete')].filter(Boolean).join(' · '), delta: delta(amountDelta(all.roas, was), (n) => num(n, 2)) }
    }
    case 'costs': {
      const r = costs.data.value?.data
      if (!r) return { ...base, loading: costs.pending.value }
      const d = amountDelta(whole.value ? r.daily.filter((x) => x.date <= whole.value!.to).reduce((n, x) => n + x.cost_micros, 0) : null, costsWas.data.value?.data.totals.cost_micros, true)
      const biggest = [...r.by_source].sort((a, b) => b.cost_micros - a.cost_micros)[0]
      return { ...base, value: usd(r.totals.cost_micros), note: biggest?.cost_micros ? t('reports.line.mostly', { v: usd(biggest.cost_micros), what: t(`costs.source.${biggest.key}`, biggest.key) }) : '', delta: delta(d, usd), spark: r.daily.map((x) => x.cost_micros), sparkTone: 'warning' }
    }
    default: {
      const r = pilot.data.value?.data
      if (!r) return { ...base, loading: pilot.pending.value }
      if (!r.after || !r.baseline) return { ...base, value: t('results.empty.title') }
      const door = (c: Record<string, unknown>) => Number(c.delivered ?? 0) + Number(c.refused ?? 0)
      const change = [r.after, r.baseline].every((x) => door((x.counts ?? {}) as Record<string, unknown>) >= MIN_SAMPLE) ? r.change?.refusal : null
      return { ...base, value: t('reports.line.refused', { p: pct(r.after.rates?.refusal) }), note: t('results.wasRate', { v: pct(r.baseline.rates?.refusal) }), delta: change == null ? null : { text: t('reports.line.sinceTrik', { n: num(Math.abs(change), 1) }), sign: Math.sign(change) as 1 | -1 | 0, tone: change < 0 ? 'good' : change > 0 ? 'bad' : 'flat' } }
    }
  }
}))

const open = (path: string) => ({ path, query: { period: period.value } })
const kpis = computed<ReportKpi[]>(() => {
  const p = cur.value
  if (!p) return []
  const was = source.value ? null : funnelWas.data.value?.data
  const decided = p.orders.confirmed + p.orders.cancelled
  const atDoor = p.orders.delivered + p.orders.refused
  return [
    { id: 'orders', label: t('reports.dash.orders'), value: p.orders.placed, hint: t('reports.dash.ordersHint', { n: num(p.orders.open) }), delta: share(relativeDelta(placedBefore.value, was?.stages.placed, false, MIN_SAMPLE)), to: open('/reports/funnel') },
    { id: 'confirmed', label: t('reports.dash.confirmation'), value: pct(p.confirmation_rate), hint: decided ? t('reports.dash.confirmationHint', { c: num(p.orders.confirmed), n: num(decided) }) : t('reports.dash.nothingYet'), delta: points(pointsDelta(p.confirmation_rate, was?.rates.confirmed, false, [decided, settledOrders(was?.stages)])), to: open(enabled('orders') ? '/reports/confirmation' : '/reports/funnel') },
    { id: 'refused', label: t('reports.dash.refusal'), value: pct(p.refusal_rate), hint: atDoor ? t('reports.dash.refusalHint', { r: num(p.orders.refused), n: num(atDoor) }) : t('reports.dash.nothingYet'), delta: points(pointsDelta(p.refusal_rate, was?.rates.refused, true, [atDoor, reached(was?.stages)])), to: open('/reports/funnel') },
    { id: 'cost', label: t('reports.dash.cost'), value: usd(p.message_costs.cost_micros), hint: t('reports.dash.costHint', { n: num(p.message_costs.messages), free: num(p.message_costs.free) }, p.message_costs.messages), to: open('/reports/costs') },
  ]
})
const quiet = computed(() => !!data.value && data.value.periods.every((p) => !p.orders.placed && !p.conversations.started && !p.message_costs.messages))
const collected = computed(() => shareOf(cur.value?.revenue.delivered_minor ?? 0, cur.value?.revenue.confirmed_minor ?? 0))
const inboxOn = computed(() => enabled('inbox'))
const sub = computed(() => {
  if (!range.value) return t('reports.sub.dashboard')
  const { from, to } = range.value
  const days = (r: { from: string; to: string }) => (r.from === r.to ? day(r.from, 'medium') : t('reports.range.span', { from: day(r.from, r.from.slice(0, 4) === r.to.slice(0, 4) ? 'short' : 'medium'), to: day(r.to, 'medium') }))
  return [days({ from, to }), before.value ? t('reports.compare.withoutToday', { days: days(before.value) }) : '', t('reports.sub.overview')].filter(Boolean).join(' · ')
})
const columns = computed(() => [
  { id: 'title', label: t('reports.overview.report') },
  { id: 'value', label: t(`reports.overview.now.${period.value}`) },
  { id: 'delta', label: before.value ? t('reports.overview.against') : t('reports.overview.change'), hideLabel: !before.value, class: before.value ? '' : 'max-xl:hidden' },
  { id: 'spark', label: t('reports.overview.days'), hideLabel: true, class: 'max-xl:hidden' },
  { id: 'open', label: t('reports.overview.open'), hideLabel: true, align: 'end' as const },
])
</script>

<template>
  <ReportsFrame report="dashboard" :ranged="false" :sub="sub" :help-label="t('reports.guide')" export-as="dashboard" :export-extra="{ source: source || undefined }">
    <template #filters>
      <UiSegmented :model-value="period" size="sm" class="shrink-0 max-md:[&>button]:h-9" :label="t('reports.periodLabel')" :options="periods" @update:model-value="(v) => pickPeriod(v as Period['key'])" />
      <ReportChip v-if="sources.length > 1" v-model="source" :label="t('reports.source')" :options="sourceOptions" />
    </template>

    <ReportBody :report="report">
      <template #loading>
        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4"><UiSkeleton v-for="n in 4" :key="n" class="h-24 w-full !rounded-card" /></div>
        <div class="mt-4 grid gap-4 lg:grid-cols-[minmax(0,2.9fr)_minmax(0,1fr)]"><UiSkeleton class="h-[30rem] w-full !rounded-card" /><UiSkeleton class="h-72 w-full !rounded-card" /></div>
      </template>
      <div v-if="data && cur" class="space-y-4">
        <UiCard v-if="quiet"><UiEmptyState variant="first-run" icon="results" :title="t('reports.dash.empty.title')" :body="t('reports.dash.empty.body')" :learn-more-href="helpUrl('reports', locale)" :learn-more-label="t('reports.guide')" /></UiCard>
        <ReportKpis :items="kpis" :label="t(`reports.range.${period}`)" phone="cards" />

        <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,2.9fr)_minmax(17rem,1fr)]">
          <!-- one line per report -->
          <section class="min-w-0 md:overflow-hidden md:rounded-card md:border md:border-line md:bg-surface" aria-labelledby="reports-list">
            <header class="flex flex-wrap items-baseline gap-x-3 py-2.5 md:border-b md:border-line md:px-4">
              <h2 id="reports-list" class="text-title font-semibold">{{ t('reports.overview.title') }}</h2>
              <p class="text-caption text-muted">{{ t(source ? 'reports.overview.allStores' : 'reports.overview.sub') }}</p>
            </header>
            <ul class="divide-y divide-line-soft border-y border-line-soft md:hidden">
              <li v-for="l in lines" :key="l.id">
                <NuxtLink :to="l.to" class="flex items-center gap-3 py-2.5">
                  <span class="min-w-0 flex-1">
                    <span class="flex items-baseline justify-between gap-3"><span class="font-semibold">{{ l.title }}</span><ReportDelta v-if="l.delta" :delta="l.delta" class="text-caption" /></span>
                    <UiSkeleton v-if="l.loading" class="mt-1 h-4 w-32" /><span v-else class="block break-words"><bdi>{{ l.value }}</bdi></span>
                    <span v-if="l.note" class="block text-caption text-muted"><bdi>{{ l.note }}</bdi></span>
                  </span>
                  <UiIcon name="chevronRight" :size="16" class="shrink-0 text-muted" />
                </NuxtLink>
              </li>
            </ul>
            <UiTable class="!rounded-none !border-0 max-md:hidden" :caption="t('reports.overview.title')" :columns="columns" :rows="lines" :row-to="(l) => l.to">
              <template #cell-title="{ row }"><span class="font-semibold">{{ row.title }}</span><span class="block max-w-72 text-caption text-muted">{{ row.about }}</span></template>
              <template #cell-value="{ row }"><UiSkeleton v-if="row.loading" class="h-4 w-28" /><template v-else><span class="block font-semibold"><bdi>{{ row.value }}</bdi></span><span v-if="row.note" class="block max-w-64 text-caption text-muted"><bdi>{{ row.note }}</bdi></span></template></template>
              <template #cell-delta="{ row }"><ReportDelta v-if="row.delta" :delta="row.delta" /><template v-else>{{ ' ' }}</template></template>
              <template #cell-spark="{ row }"><ReportSpark v-if="row.spark.length > 2" :values="row.spark" :tone="row.sparkTone" /><template v-else>{{ ' ' }}</template></template>
              <template #cell-open="{ row }"><UiButton size="sm" variant="secondary" :to="row.to" :aria-label="t('reports.overview.openReport', { report: row.title })">{{ t('reports.overview.open') }}<UiIcon name="chevronRight" :size="14" /></UiButton></template>
            </UiTable>
          </section>

          <div class="grid gap-4 md:max-lg:grid-cols-2">
            <!-- money: what was confirmed, and how much of it has been collected at the door -->
            <UiCard :title="t('reports.dash.revenue')">
              <template #help><UiHelp :title="t('reports.dash.revenue')" :text="t('reports.dash.revenueHelp')" :href="helpUrl('reports', locale)" /></template>
              <dl class="space-y-3">
                <div v-for="r in [{ id: 'c', label: t('reports.dash.revConfirmed'), v: cur.revenue.confirmed_minor, fill: 'bg-indigo' }, { id: 'd', label: t('reports.dash.revDelivered'), v: cur.revenue.delivered_minor, fill: 'bg-success' }]" :key="r.id">
                  <div class="flex items-baseline justify-between gap-3"><dt>{{ r.label }}</dt><dd class="font-semibold tabular-nums"><bdi>{{ money(r.v, cur.revenue.currency) }}</bdi></dd></div>
                  <div class="mt-1.5 h-1.5 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><div class="h-full rounded-pill" :class="r.fill" :style="{ width: `${barWidth(r.v, cur.revenue.confirmed_minor)}%` }" /></div>
                </div>
              </dl>
              <p class="mt-3 text-caption text-muted">{{ collected === null ? t('reports.dash.revNone') : t('reports.dash.revShare', { p: pct(collected, 0) }) }}</p>
              <NuxtLink :to="open('/reports/funnel')" class="relative mt-2 inline-block text-indigo hit-44 hover:underline">{{ t('reports.dash.toFunnel') }}</NuxtLink>
            </UiCard>

            <!-- customers waiting: now, and how fast they were answered in the period -->
            <UiCard :title="t('reports.dash.conversations')">
              <ReportFacts
                :items="[
                  { id: 'first', label: t('reports.dash.firstResponse'), value: time(cur.conversations.first_response_avg_seconds) },
                  { id: 'new', label: t('reports.dash.started'), value: num(cur.conversations.started) },
                  { id: 'late', label: t('reports.dash.missed'), value: num(lateCount(cur.conversations.targets_missed)), tone: cur.conversations.targets_missed > 0 ? 'warning' : 'default' },
                ]"
              />
              <p class="mt-3 text-caption font-medium text-muted">{{ t('reports.dash.now') }}</p>
              <ul class="mt-1.5 grid grid-cols-2 gap-2">
                <li v-for="w in [{ id: 'unread', n: data.now.unread_conversations, to: '/inbox', hot: false }, { id: 'overdue', n: data.now.overdue_conversations, to: '/inbox?od=1', hot: data.now.overdue_conversations > 0 }]" :key="w.id">
                  <component :is="inboxOn ? NuxtLink : 'div'" :to="inboxOn ? w.to : undefined" class="block rounded-control px-3 py-2" :class="[w.hot ? 'bg-warning-bg text-warning' : 'bg-surface-sunken', { 'hover:bg-surface-hover': inboxOn && !w.hot }]">
                    <span class="block text-h2 font-bold tabular-nums">{{ num(w.n) }}</span><span class="text-caption" :class="w.hot ? '' : 'text-muted'">{{ t(`reports.dash.${w.id}`) }}</span>
                  </component>
                </li>
              </ul>
              <NuxtLink :to="open('/reports/agents')" class="relative mt-2.5 inline-block text-indigo hit-44 hover:underline">{{ t('reports.dash.toAgents') }}</NuxtLink>
            </UiCard>

            <BudgetCard short />
          </div>
        </div>

        <footer class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2 text-caption text-muted">
          <p class="min-w-0 flex-1 basis-80">{{ t('reports.dash.note', { zone: data.timezone, at: formatDateTime(data.generated_at, locale, data.timezone) }) }}</p>
          <NuxtLink to="/settings/report-emails" class="relative inline-flex items-center gap-1.5 text-indigo hit-44 hover:underline"><UiIcon name="mail" :size="14" />{{ t('reports.overview.email') }}</NuxtLink>
        </footer>
      </div>
    </ReportBody>
  </ReportsFrame>
</template>
