<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from '../../components/ReportFacts.vue'
import type { ReportKpi } from '../../components/ReportKpis.vue'
import { clearlyHigher, courierPlaces, courierTotals, MIN_FINISHED, otherCurrencies, pointsDelta, type CourierPlace } from '../../utils/charts'
import { courierName } from '../../utils/couriers'
import { shareOf } from '../../utils/reports'

/**
 * The couriers report (W34, #203): who delivers, where, how fast and what it costs, over the parcels booked in the period.
 * A best courier is named only where it delivers
 * clearly better than the next one, over enough parcels each.
 */
type Row = components['schemas']['CourierScorecardRow']
interface Scorecard { data: Row[]; meta: { timezone?: string; currency?: string; suggestions?: { decided?: number; overridden?: number; override_rate?: number | null } } }

const { t, num, pct, money, round: roundIn, points, count, locale, currency: shopCurrency } = useReportText()
const { can } = usePermissions()
const { range, before, key, days, last90 } = useReportRange()
const governorates = useGovernorates()
const phone = usePhone()
const tight = useTight()

const provider = ref('')
const group = ref<string>('governorate')
const place = ref('')
// the couriers themselves decide the filter's options, so they are asked for without it
const report = useReport<Scorecard>('couriers', async () => {
  const res = await useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { ...range.value, group: 'courier' } } })
  return { ...res, data: res.data ? { data: res.data as Scorecard } : undefined }
}, [key])
const all = computed(() => report.data.value?.data ?? null)
/** The amounts' currency and the days' time zone are the report's own (the shop's when it was counted). */
const currency = computed(() => report.data.value?.meta.currency ?? shopCurrency.value)
const round = (minor?: number | null) => roundIn(minor, currency.value)
const earlier = useReportExtra('couriers-before', () => !!before.value, () => useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { ...before.value!, group: 'courier' } } }), [key])
const zones = useReportExtra('couriers-zones', () => true, () => useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { ...range.value, group: group.value === 'area' ? 'area' : 'governorate', ...(group.value === 'area' && place.value ? { governorate: place.value } : {}) } } }), [key, group, place])
watch(group, () => (place.value = ''))

const name = courierName
const only = <T extends { provider: string }>(rows: readonly T[] | null | undefined) => (rows ?? []).filter((r) => !provider.value || r.provider === provider.value)
const rows = computed(() => [...only(all.value)].sort((a, b) => b.shipments - a.shipments))
const total = computed(() => courierTotals(rows.value))
const was = computed(() => (earlier.data.value && !report.pending.value ? courierTotals(only(earlier.data.value.data)) : null))
const others = computed(() => otherCurrencies(rows.value))
const everything = computed(() => courierTotals(all.value ?? []))
const finishedOf = (s: { delivered: number; refused: number } | null) => (s ? s.delivered + s.refused : 0)
/** Cash and fees are known once a courier's settlement is imported: until then there is nothing to show, not zero. */
const settled = (s: { fees?: number; collected?: number; cod_collected?: number }) => !!(s.fees || s.collected || s.cod_collected)
const refusedShare = (r: { delivered: number; refused: number }) => shareOf(r.refused, r.delivered + r.refused)

const kpis = computed<ReportKpi[]>(() => {
  const s = total.value
  return [
    { id: 'delivered', label: t('reports.couriers.delivered'), value: pct(s.rate), hint: t('reports.couriers.deliveredOf', { d: num(s.delivered), n: num(s.delivered + s.refused) }, s.delivered + s.refused), delta: points(pointsDelta(s.rate, was.value?.rate, false, [finishedOf(s), finishedOf(was.value)])) },
    { id: 'days', label: t('reports.couriers.avgDays'), value: num(s.days, 1), hint: s.attempts === null ? undefined : t('reports.couriers.attempts', { n: num(s.attempts, 1) }, s.attempts) },
    { id: 'refused', label: t('reports.dash.refusal'), value: s.refused, tone: s.refused ? 'danger' : 'default', hint: pct(refusedShare(s)) },
    { id: 'fees', label: t('reports.couriers.fees'), value: settled(s) ? round(s.fees) : '–', hint: s.collected ? t('reports.couriers.ofCash', { p: pct(s.fees / s.collected) }) : t('reports.couriers.notSettled') },
    { id: 'cash', label: t('reports.couriers.collected'), value: settled(s) ? round(s.collected) : '–', hint: t('reports.couriers.settlements') },
  ]
})
const columns = computed(() => [
  { id: 'name', label: t('reports.funnel.by.courier') },
  { id: 'parcels', label: t('reports.couriers.parcels'), numeric: true },
  { id: 'delivered', label: t('reports.couriers.delivered'), numeric: true },
  { id: 'refused', label: t('reports.couriers.refused'), numeric: true },
  { id: 'rate', label: t('reports.profit.deliveryRate'), numeric: true },
  { id: 'days', label: t('reports.couriers.daysShort'), numeric: true },
  { id: 'tries', label: t('reports.couriers.tries'), numeric: true },
  { id: 'pays', label: t('reports.couriers.pays'), numeric: true },
  { id: 'cash', label: t('reports.couriers.collected'), numeric: true },
  { id: 'fees', label: t('reports.couriers.fees'), numeric: true },
])
const lines = computed(() => {
  const list = rows.value.map((r) => ({
    id: r.provider, name: name(r.provider), share: t('reports.couriers.ofParcels', { p: pct(shareOf(r.shipments, everything.value.shipments), 0) }), parcels: num(r.shipments), moving: r.in_transit ? t('reports.line.moving', { n: num(r.in_transit) }) : '', delivered: num(r.delivered), refused: num(r.refused), refusedShare: pct(refusedShare(r)),
    rate: r.delivery_rate ?? null, days: num(r.avg_days_to_deliver, 1), tries: num(r.avg_attempts, 1), pays: r.avg_settlement_days == null ? '–' : t('reports.couriers.days', { n: num(r.avg_settlement_days, 1) }, r.avg_settlement_days), cash: settled(r) ? round(r.cod_collected ?? 0) : '–', fees: settled(r) ? round(r.fees ?? 0) : '–', others: otherCurrencies([r]), ofCash: r.cod_collected ? t('reports.couriers.ofCash', { p: pct((r.fees ?? 0) / r.cod_collected) }) : '',
  }))
  const s = total.value
  return list.length > 1 ? [...list, { id: 'all', name: t('reports.funnel.all.courier'), share: '', parcels: num(s.shipments), moving: '', delivered: num(s.delivered), refused: num(s.refused), refusedShare: pct(refusedShare(s)), rate: s.rate, days: num(s.days, 1), tries: num(s.attempts, 1), pays: ' ', cash: settled(s) ? round(s.collected) : '–', fees: settled(s) ? round(s.fees) : '–', others: others.value, ofCash: '' }] : list
})
const phoneFacts = (l: (typeof lines.value)[number]): ReportFact[] => [
  { id: 'parcels', label: t('reports.couriers.parcels'), value: l.parcels, note: l.moving || undefined }, { id: 'delivered', label: t('reports.couriers.delivered'), value: l.delivered }, { id: 'refused', label: t('reports.couriers.refused'), value: l.refused, note: l.refusedShare }, { id: 'days', label: t('reports.couriers.avgDays'), value: l.days },
  { id: 'tries', label: t('reports.couriers.tries'), value: l.tries }, { id: 'pays', label: t('reports.couriers.pays'), value: l.pays }, { id: 'cash', label: t('reports.couriers.collected'), value: l.cash }, { id: 'fees', label: t('reports.couriers.fees'), value: l.fees, note: l.ofCash || undefined },
  ...l.others.map((o) => ({ id: o.currency, label: currencyLabel(o.currency, locale.value), value: t('reports.couriers.otherLine', { cash: money(o.cod_collected, o.currency), fees: money(o.fees, o.currency) }) })),
]

// by place
const places = computed(() => courierPlaces(only(zones.data.value?.data)))
const providers = computed(() => rows.value.slice(0, 4).map((r) => r.provider))
const placeName = (p: CourierPlace) => (p.governorate ? governorates.nameOf(p.governorate) ?? p.governorate : t('reports.funnel.notSet')) + (group.value === 'area' ? ` · ${p.area ?? t('reports.funnel.notSet')}` : '')
const { shown, left, more } = useMore(() => places.value, 12, () => `${key.value}${group.value}${place.value}${provider.value}`)
const groups = computed(() => (['governorate', 'area'] as const).map((g) => ({ value: g as string, label: t(`reports.couriers.by.${g}`) })))
const placeOptions = computed(() => [{ value: '', label: t('reports.funnel.all.governorate') }, ...governorates.options.value])
const providerOptions = computed(() => [{ value: '', label: t('reports.all') }, ...[...(all.value ?? [])].sort((a, b) => b.shipments - a.shipments).map((r) => ({ value: r.provider, label: name(r.provider) }))])
const zoneColumns = computed(() => [
  { id: 'place', label: t(`reports.couriers.by.${group.value}`) },
  { id: 'parcels', label: t('reports.couriers.parcels'), numeric: true },
  ...providers.value.map((p) => ({ id: `p-${p}`, label: name(p), numeric: true })),
  { id: 'refused', label: t('reports.couriers.refused'), numeric: true },
  { id: 'best', label: t('reports.couriers.bestHere') },
])
const zoneRows = computed(() => shown.value.map((p) => ({ ...p, id: p.key, place: placeName(p), parcels: num(p.shipments) })))
const cellNote = (c: Row) => [count('parcels', c.shipments), c.avg_days_to_deliver == null ? '' : t('reports.couriers.days', { n: num(c.avg_days_to_deliver, 1) }, c.avg_days_to_deliver)].filter(Boolean).join(' · ')
const lead = (p: CourierPlace) => (p.best ? t('reports.couriers.lead', { n: num(p.best.lead, 1) }) : '')

/** One finding, when the numbers carry it (enough parcels with both, and more than chance): a place where parcels went with a courier that another one clearly beats. */
const finding = computed(() => {
  let top: { place: string; courier: string; n: number; rate: number; best: string; bestRate: number; fewer: number } | null = null
  for (const p of places.value) {
    if (!p.best) continue
    for (const c of Object.values(p.cells)) {
      const finished = finishedOf(c)
      const best = p.cells[p.best.provider]!
      if (c.provider === p.best.provider || c.delivery_rate == null || finished < MIN_FINISHED || !clearlyHigher({ hit: best.delivered, of: finishedOf(best) }, { hit: c.delivered, of: finished }, 1.64)) continue
      const fewer = Math.round((p.best.rate - c.delivery_rate) * finished)
      if (fewer >= 2 && fewer > (top?.fewer ?? 0)) top = { place: placeName(p), courier: name(c.provider), n: finished, rate: c.delivery_rate, best: name(p.best.provider), bestRate: p.best.rate, fewer }
    }
  }
  return top
})
const suggestions = computed(() => report.data.value?.meta.suggestions ?? null)
const rules = computed(() => (can('couriers.settings.view') ? '/settings/shipping' : null))
const compared = computed(() => places.value.filter((p) => p.best).slice(0, 8))
const tone = (rate: number | null) => (rate !== null && total.value.rate !== null && rate >= total.value.rate ? 'bg-success' : 'bg-indigo')
</script>

<template>
  <ReportsFrame report="couriers" comparable :zone="report.data.value?.meta.timezone" :sub="t('reports.sub.couriers')">
    <template #filters><ReportChip v-if="providerOptions.length > 2" v-model="provider" :label="t('reports.funnel.by.courier')" :options="providerOptions" /></template>
    <ReportBody :report="report">
      <template v-if="all">
        <UiCard v-if="!total.shipments">
          <UiEmptyState variant="filtered" icon="truck" :title="t('reports.empty.title')" :body="t('reports.couriers.empty')"><UiButton v-if="days < 90" variant="secondary" size="sm" @click="last90">{{ t('reports.range.90d') }}</UiButton></UiEmptyState>
        </UiCard>
        <div v-else class="space-y-4">
          <ReportKpis :items="kpis" :label="t('reports.tabs.couriers')" phone="cards" />
          <UiCard v-if="others.length" :title="t('reports.couriers.otherTitle')" :description="t('reports.couriers.otherBody')" data-other-currencies>
            <ReportFacts :items="others.map((o) => ({ id: o.currency, label: currencyLabel(o.currency, locale), value: t('reports.couriers.otherLine', { cash: money(o.cod_collected, o.currency), fees: money(o.fees, o.currency) }) }))" />
          </UiCard>
          <UiAlert v-if="finding" tone="info">
            {{ t('reports.couriers.finding', { place: finding.place, n: num(finding.n), courier: finding.courier, rate: pct(finding.rate), best: finding.best, bestRate: pct(finding.bestRate) }) }} {{ t(`reports.couriers.fewer.${pluralForm(finding.fewer, locale)}`, { n: num(finding.fewer) }) }}
            <template v-if="rules" #action><UiButton size="sm" variant="secondary" :to="rules">{{ t('reports.couriers.rules') }}</UiButton></template>
          </UiAlert>

          <div class="grid items-start gap-4 min-[88rem]:grid-cols-[minmax(0,3fr)_minmax(0,1fr)]">
            <div class="min-w-0 space-y-4">
              <section v-if="tight" class="gap-2.5 max-md:space-y-2.5 md:grid md:grid-cols-2" :aria-label="t('reports.funnel.tableTitle.courier')">
                <h2 class="font-semibold md:col-span-2">{{ t('reports.funnel.tableTitle.courier') }}</h2>
                <article v-for="l in lines.filter((x) => x.id !== 'all')" :key="l.id" class="rounded-card border border-line bg-surface p-3.5">
                  <header class="flex items-center justify-between gap-3"><div class="flex min-w-0 items-center gap-2.5"><UiAvatar :id="l.id" :name="l.name" square size="sm" /><div class="min-w-0"><h3 class="truncate font-semibold">{{ l.name }}</h3><p class="text-caption text-muted">{{ l.share }}</p></div></div><bdi class="text-h2 font-bold tabular-nums">{{ pct(l.rate) }}</bdi></header>
                  <div class="my-2.5 h-1.5 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><div class="h-full rounded-pill" :class="tone(l.rate)" :style="{ width: `${(l.rate ?? 0) * 100}%` }" /></div>
                  <ReportFacts :items="phoneFacts(l)" />
                </article>
              </section>
              <UiCard v-else flush class="overflow-hidden" :title="t('reports.funnel.tableTitle.courier')" :description="t('reports.couriers.booked')">
                <UiTable class="!rounded-none !border-0 [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t('reports.funnel.tableTitle.courier')" :columns="columns" :rows="lines">
                  <template #cell-name="{ row }"><span class="inline-flex items-center gap-2"><UiAvatar v-if="row.id !== 'all'" :id="row.id" :name="row.name" square size="xs" /><span><span class="block font-semibold whitespace-nowrap">{{ row.name }}</span><span v-if="row.share" class="block text-caption whitespace-nowrap text-muted">{{ row.share }}</span></span></span></template>
                  <template #cell-parcels="{ row }">{{ row.parcels }}<span v-if="row.moving" class="block text-caption whitespace-nowrap text-muted">{{ row.moving }}</span></template>
                  <template #cell-refused="{ row }">{{ row.refused }}<span class="block text-caption font-normal text-muted"><bdi>{{ row.refusedShare }}</bdi></span></template>
                  <template #cell-rate="{ row }"><span class="inline-flex items-center gap-2.5"><span v-if="row.id !== 'all'" class="h-1.5 w-11 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-pill" :class="tone(row.rate)" :style="{ width: `${(row.rate ?? 0) * 100}%` }" /></span><bdi class="font-semibold">{{ pct(row.rate) }}</bdi></span></template>
                  <template #cell-pays="{ row }"><span class="whitespace-nowrap">{{ row.pays }}</span></template>
                  <template #cell-cash="{ row }"><bdi class="whitespace-nowrap">{{ row.cash }}</bdi><bdi v-for="o in row.others" :key="o.currency" class="block text-caption font-normal whitespace-nowrap text-muted">{{ money(o.cod_collected, o.currency) }}</bdi></template>
                  <template #cell-fees="{ row }"><bdi class="whitespace-nowrap">{{ row.fees }}</bdi><span v-if="row.ofCash" class="block text-caption whitespace-nowrap text-muted">{{ row.ofCash }}</span><bdi v-for="o in row.others" :key="o.currency" class="block text-caption font-normal whitespace-nowrap text-muted">{{ money(o.fees, o.currency) }}</bdi></template>
                </UiTable>
              </UiCard>

              <UiCard flush class="overflow-hidden" :title="t('reports.couriers.byPlace')" :description="t('reports.couriers.byPlaceSub')">
                <template #actions>
                  <UiSegmented v-model="group" size="sm" class="max-md:[&>button]:h-10" :label="t('reports.funnel.splitBy')" :options="groups" />
                  <ReportChip v-if="group === 'area'" v-model="place" bare :label="t('reports.funnel.by.governorate')" :options="placeOptions" />
                </template>
                <div v-if="zones.pending.value && !zones.data.value" class="p-4" aria-busy="true"><UiSkeletonRows shape="table" /></div>
                <p v-else-if="!places.length" class="px-4 py-3 text-muted">{{ t('reports.empty.title') }}</p>
                <ul v-else-if="phone" class="divide-y divide-line-soft px-4">
                  <li v-for="p in shown" :key="p.key" class="space-y-1.5 py-3">
                    <p class="flex items-start justify-between gap-2"><bdi class="font-semibold">{{ placeName(p) }}</bdi><span class="shrink-0 text-caption text-muted">{{ count('parcels', p.shipments) }}</span></p>
                    <p v-for="c in providers.filter((x) => p.cells[x])" :key="c" class="grid grid-cols-[4.5rem_minmax(0,1fr)_3.25rem] items-center gap-x-2.5" :class="p.best?.provider === c ? '' : 'text-muted'">
                      <span class="truncate" :class="{ 'font-semibold': p.best?.provider === c }">{{ name(c) }}</span>
                      <span class="h-1.5 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-pill" :class="p.best?.provider === c ? 'bg-success' : 'bg-line-strong/60'" :style="{ width: `${(p.cells[c]!.delivery_rate ?? 0) * 100}%` }" /></span>
                      <bdi class="text-end font-semibold tabular-nums" :class="{ 'text-success': p.best?.provider === c }">{{ pct(p.cells[c]!.delivery_rate) }}</bdi>
                      <span class="col-span-2 col-start-2 text-caption text-muted">{{ cellNote(p.cells[c]!) }}</span>
                    </p>
                    <UiChip v-if="p.best" tone="mute">{{ t('reports.couriers.bestIs', { name: name(p.best.provider) }) }} {{ lead(p) }}</UiChip>
                    <p v-else-if="p.unclear !== 'alone'" class="text-caption text-muted">{{ t(`reports.couriers.unclear.${p.unclear}`) }}</p>
                  </li>
                </ul>
                <UiTable v-else class="!rounded-none !border-0" :caption="t('reports.couriers.byPlace')" :columns="zoneColumns" :rows="zoneRows">
                  <template #cell-place="{ row }"><bdi class="font-semibold">{{ row.place }}</bdi></template>
                  <template v-for="c in providers" :key="c" #[`cell-p-${c}`]="{ row }">
                    <template v-if="row.cells[c]">
                      <span class="inline-flex items-center gap-2.5"><span class="h-1.5 w-14 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-pill" :class="row.best?.provider === c ? 'bg-success' : 'bg-line-strong/60'" :style="{ width: `${(row.cells[c]!.delivery_rate ?? 0) * 100}%` }" /></span><bdi class="font-semibold" :class="{ 'text-success': row.best?.provider === c }">{{ pct(row.cells[c]!.delivery_rate) }}</bdi></span>
                      <span class="block text-caption whitespace-nowrap text-muted">{{ cellNote(row.cells[c]!) }}</span>
                    </template>
                    <span v-else class="text-muted">—</span>
                  </template>
                  <template #cell-refused="{ row }">{{ num(row.refused) }}<span class="block text-caption text-muted"><bdi>{{ pct(refusedShare(row)) }}</bdi></span></template>
                  <template #cell-best="{ row }"><span v-if="row.best" class="whitespace-nowrap"><b class="font-semibold">{{ name(row.best.provider) }}</b> <bdi class="text-caption text-muted">{{ lead(row) }}</bdi></span><span v-else class="text-caption text-muted">{{ t(`reports.couriers.unclear.${row.unclear}`) }}</span></template>
                </UiTable>
                <div class="max-md:px-4"><ReportMore :left="left" @more="more" /></div>
              </UiCard>
            </div>

            <UiCard v-if="compared.length || suggestions?.decided" :title="t('reports.couriers.best')" :description="t('reports.couriers.bestSub')">
              <ul v-if="compared.length" class="divide-y divide-line-soft">
                <li v-for="p in compared" :key="p.key" class="flex items-center justify-between gap-2 py-2"><span class="min-w-0 truncate"><bdi>{{ placeName(p) }}</bdi></span><span class="flex shrink-0 items-center gap-2 text-caption text-muted"><bdi>{{ pct(p.best!.rate) }}</bdi><UiChip>{{ name(p.best!.provider) }}</UiChip></span></li>
              </ul>
              <p class="mt-3 text-caption text-muted">{{ t('reports.couriers.bestNote', { n: num(MIN_FINISHED) }) }} {{ t('reports.couriers.suggest') }}<template v-if="suggestions?.decided">{{ ' ' }}{{ t('reports.couriers.followed', { n: num(suggestions.decided - (suggestions.overridden ?? 0)), all: num(suggestions.decided), p: pct(suggestions.override_rate) }, suggestions.decided) }}</template></p>
              <UiButton v-if="rules" class="mt-3" size="sm" variant="secondary" :to="rules">{{ t('reports.couriers.rules') }}<UiIcon name="chevronRight" :size="14" /></UiButton>
            </UiCard>
          </div>
          <p class="text-caption text-muted">{{ t('reports.couriers.note', { currency: currencyLabel(currency, locale) }) }}</p>
        </div>
      </template>
    </ReportBody>
  </ReportsFrame>
</template>
