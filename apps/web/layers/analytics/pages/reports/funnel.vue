<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from '../../components/ReportFacts.vue'
import type { ReportKpi } from '../../components/ReportKpis.vue'
import type { ReportRow } from '../../components/ReportRows.vue'
import { clearlyHigher, extreme, pointsDelta } from '../../utils/charts'
import { barWidth, funnelSteps, shareOf } from '../../utils/reports'

/**
 * The order funnel (W24, #141): of the cash-on-delivery orders placed in the period, how many Trik contacted, how many
 * were confirmed, shipped and delivered, and where the rest went. Split by store, governorate or courier; picking
 * one shows the funnel of that one alone.
 */
type Funnel = components['schemas']['OrderFunnel']
type By = 'source' | 'governorate' | 'courier' | 'branch'
type Group = Funnel['groups'][number] & { id: string; name: string }

const { t, num, pct, points, count, locale } = useReportText()
const { can } = usePermissions()
const { range, before, key, days, last90 } = useReportRange()
const governorates = useGovernorates()
const branches = useBranches()
const phone = usePhone()

const by = ref<string>('source')
const picked = ref('')
const report = useReport<Funnel>('funnel', () => useApi().GET('/analytics/funnel', { params: { ...inWorkspace(), query: { ...range.value, by: by.value as By } } }), [key, by])
const { data } = report
const earlier = useReportExtra('funnel-before', () => !!before.value, () => useApi().GET('/analytics/funnel', { params: { ...inWorkspace(), query: { ...before.value!, by: by.value as By } } }), [key, by])
watch(by, () => (picked.value = ''))

const NONE = '__none__'
// what is on screen while a new split loads is still the last one: name it by the answer, not by the button
const split = computed<By>(() => (data.value?.by as By | null) ?? 'source')
const groupName = (k: string | null) => (k === null ? t(split.value === 'branch' ? 'branches.none' : 'reports.funnel.notSet') : split.value === 'branch' ? (branches.nameOf(k) ?? t('branches.one')) : split.value === 'source' ? t(`reports.sources.${k}`, k) : split.value === 'governorate' ? (governorates.nameOf(k) ?? k) : k)
const groups = computed<Group[]>(() => (data.value?.groups ?? []).map((g) => ({ ...g, id: g.key ?? NONE, name: groupName(g.key) })).sort((a, b) => b.stages.placed - a.stages.placed))
const pickOptions = computed(() => [{ value: '', label: t(`reports.funnel.all.${split.value}`) }, ...groups.value.map((g) => ({ value: g.id, label: g.name }))])
const one = computed(() => groups.value.find((g) => g.id === picked.value) ?? null)
const stages = computed(() => one.value?.stages ?? data.value?.stages ?? null)
const was = computed(() => {
  const e = report.pending.value ? null : earlier.data.value?.data // never a new period beside the last one
  return (picked.value ? e?.groups.find((g) => (g.key ?? NONE) === picked.value)?.stages : e?.stages) ?? null
})
type Stages = Funnel['stages']
const atDoor = (s: Stages | null) => (s ? s.delivered + s.refused : 0)
const decided = (s: Stages | null) => (s ? s.confirmed + s.cancelled : 0)
const refusal = (s: Stages | null) => (s ? shareOf(s.refused, s.delivered + s.refused) : null)
const cancellation = (s: Stages | null) => (s ? shareOf(s.cancelled, s.confirmed + s.cancelled) : null)
const confirmation = (s: Stages) => shareOf(s.confirmed, s.confirmed + s.cancelled)

const steps = computed(() => {
  const s = stages.value
  if (!s) return []
  const list = funnelSteps(s)
  return list.map((x, i) => {
    const moving = Math.max(0, x.lost - s.refused)
    const lost = x.id === 'delivered' && x.lost > 0 ? t('reports.funnel.lost.deliveredBoth', { n: num(x.lost), r: num(Math.min(s.refused, x.lost)), w: num(moving) }) : x.lost > 0 ? t(`reports.funnel.lost.${x.id}`, { n: num(x.lost) }) : ''
    return { ...x, lost, ofBefore: i ? shareOf(x.count, list[i - 1]!.count) : null }
  })
})
const kpis = computed<ReportKpi[]>(() => {
  const s = stages.value
  if (!s) return []
  return [
    { id: 'refused', label: t('reports.funnel.refused'), value: s.refused, tone: s.refused ? 'danger' : 'default', hint: t('reports.funnel.refusedOf', { p: pct(refusal(s)), n: num(s.delivered + s.refused) }), delta: points(pointsDelta(refusal(s), refusal(was.value), true, [atDoor(s), atDoor(was.value)])) },
    { id: 'cancelled', label: t('reports.funnel.cancelled'), value: s.cancelled, hint: t('reports.funnel.cancelledOf', { p: pct(cancellation(s)), n: num(s.confirmed + s.cancelled) }, s.confirmed + s.cancelled), delta: points(pointsDelta(cancellation(s), cancellation(was.value), true, [decided(s), decided(was.value)])) },
  ]
})
const look = computed<ReportFact[]>(() => {
  const named = groups.value.filter((g) => g.key !== null)
  if (named.length < 2) return []
  // an order gets its courier when it ships: a courier has no confirmations or cancellations of its own to look at
  const early = split.value !== 'courier'
  const worst = extreme(named, (g) => refusal(g.stages), (g) => atDoor(g.stages))
  const low = extreme(named, (g) => confirmation(g.stages), (g) => decided(g.stages), undefined, 'min')
  const lost = extreme(named, (g) => g.stages.cancelled, (g) => g.stages.placed, 1)
  return [
    ...(worst && worst.value > 0 ? [{ id: 'worst', label: t('reports.funnel.look.refusal'), value: `${worst.row.name} · ${pct(worst.value)}`, tone: 'danger' as const }] : []),
    ...(early && low && low.value < 1 ? [{ id: 'low', label: t('reports.funnel.look.confirmation'), value: `${low.row.name} · ${pct(low.value)}` }] : []),
    ...(early && lost && lost.value > 0 ? [{ id: 'lost', label: t('reports.funnel.look.cancelled'), value: `${lost.row.name} · ${num(lost.value)}` }] : []),
  ]
})

const list = computed(() => (one.value ? [one.value] : groups.value))
const { shown, left, more } = useMore(() => list.value, 20, () => `${key.value}${by.value}${picked.value}`)
const overall = computed(() => refusal(data.value?.stages ?? null))
/** Red: refused clearly more often than the shop's own average, on enough parcels to mean it. */
const high = (s: Stages) => {
  const all = data.value?.stages ?? null
  if (overall.value === null || atDoor(s) < 10 || (refusal(s) ?? 0) < overall.value * 1.3) return false
  return clearlyHigher({ hit: s.refused, of: atDoor(s) }, { hit: all!.refused - s.refused, of: atDoor(all) - atDoor(s) }, 1.64)
}
const columns = computed(() => [
  { id: 'name', label: t(`reports.funnel.by.${split.value}`), primary: true },
  ...(['placed', 'confirmed', 'shipped', 'delivered'] as const).map((id) => ({ id, label: t(`reports.funnel.stage.${id}`), numeric: true })),
  { id: 'refused', label: t('reports.funnel.refused'), numeric: true },
  { id: 'rate', label: t('reports.funnel.refusalRate'), numeric: true },
])
const cells = (id: string, name: string, s: Stages) => ({ id, name, stages: s, placed: num(s.placed), confirmed: num(s.confirmed), shipped: num(s.shipped), delivered: num(s.delivered), refused: num(s.refused), rate: pct(refusal(s)), high: high(s) })
const rows = computed(() => [...shown.value.map((g) => cells(g.id, g.name, g.stages)), ...(!one.value && data.value && groups.value.length > 1 ? [{ ...cells('all', t(`reports.funnel.all.${split.value}`), data.value.stages), high: false }] : [])])
const phoneRows = computed<ReportRow[]>(() => rows.value.map((r) => ({
  id: r.id, title: r.name, sub: count('orders', r.stages.placed), chip: { tone: r.high ? 'bad' : 'mute', text: t('reports.funnel.refusedChip', { n: r.refused, p: r.rate }) },
  facts: (['confirmed', 'shipped', 'delivered'] as const).map((s) => ({ label: t(`reports.funnel.stage.${s}`), value: pct(shareOf(r.stages[s], r.stages.placed)) })),
})))
const bys = computed(() => ([...(['source', 'governorate', 'courier'] as const), ...(branches.branches.value.length ? ['branch' as const] : [])]).map((b) => ({ value: b as string, label: t(`reports.funnel.by.${b}`) })))
// another workspace, or the last branch was deleted: a split that is no longer offered goes back to the first
watch(bys, (list) => { if (!list.some((b) => b.value === by.value)) by.value = 'source' })
</script>

<template>
  <ReportsFrame report="funnel" comparable help="reports-funnel" :sub="t('reports.sub.funnel')" export-as="funnel" :export-extra="{ by: by as By }">
    <ReportBody :report="report">
      <template #loading><div class="grid gap-4 lg:grid-cols-[minmax(0,2.15fr)_minmax(0,1fr)]"><UiSkeleton class="h-96 w-full !rounded-card" /><UiSkeleton class="h-96 w-full !rounded-card" /></div></template>
      <template v-if="data && stages">
        <UiCard v-if="!data.stages.placed">
          <UiEmptyState variant="filtered" icon="orders" :title="t('reports.empty.title')" :body="t('reports.empty.orders')"><UiButton v-if="days < 90" variant="secondary" size="sm" @click="last90">{{ t('reports.range.90d') }}</UiButton></UiEmptyState>
        </UiCard>
        <div v-else class="space-y-4">
          <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,2.15fr)_minmax(0,1fr)]">
            <UiCard :title="t('reports.funnel.title')" :description="one ? one.name : count('cod', stages.placed)">
              <ol class="space-y-3.5">
                <li v-for="s in steps" :key="s.id" class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 md:grid-cols-[10.5rem_minmax(0,1fr)_4rem_3.5rem_8.5rem]">
                  <span class="font-medium">{{ t(`reports.funnel.stage.${s.id}`) }}</span>
                  <span class="h-2.5 overflow-hidden rounded-chip bg-surface-sunken max-md:order-last max-md:col-span-2 md:h-[22px]" aria-hidden="true"><span class="block h-full rounded-chip" :class="s.id === 'delivered' ? 'bg-success' : 'bg-indigo'" :style="{ width: `${barWidth(s.count, stages.placed)}%` }" /></span>
                  <span class="text-end font-semibold tabular-nums">{{ num(s.count) }}<span class="font-normal text-muted md:hidden"> · <bdi>{{ pct(s.ofPlaced) }}</bdi></span></span>
                  <span class="text-end text-muted tabular-nums max-md:hidden"><bdi>{{ pct(s.ofPlaced) }}</bdi></span>
                  <span class="text-end text-caption text-muted max-md:hidden">{{ s.ofBefore === null ? t('reports.funnel.ofPlaced') : t('reports.funnel.ofBefore', { p: pct(s.ofBefore, 0) }) }}</span>
                  <span v-if="s.lost || s.ofBefore !== null" class="order-last text-caption text-muted max-md:col-span-2 md:col-span-4 md:col-start-2" :class="s.lost ? '' : 'md:hidden'"><span v-if="s.ofBefore !== null" class="md:hidden">{{ t('reports.funnel.ofBefore', { p: pct(s.ofBefore, 0) }) }}<template v-if="s.lost"> · </template></span>{{ s.lost }}</span>
                </li>
              </ol>
              <p class="mt-4 text-caption text-muted max-md:border-t max-md:border-line max-md:pt-3">{{ t('reports.funnel.note') }}</p>
            </UiCard>
            <div class="space-y-3">
              <ReportKpis :items="kpis" :label="t('reports.funnel.lostLabel')" class="lg:!grid-cols-1">
                <template #help-refused><UiHelp :title="t('reports.funnel.refused')" :text="t('reports.funnel.refusedHelp')" :href="helpUrl('reports-funnel', locale)" /></template>
              </ReportKpis>
              <UiCard v-if="look.length" :title="t('reports.funnel.look.title')">
                <ReportFacts :items="look" />
                <p class="mt-3 text-caption text-muted">{{ t('reports.funnel.look.note') }} <NuxtLink v-if="can('analytics.reports.view')" to="/results" class="text-indigo hover:underline">{{ t('reports.funnel.look.link') }}</NuxtLink></p>
              </UiCard>
            </div>
          </div>
          <UiCard class="min-w-0 overflow-hidden" :title="t(`reports.funnel.tableTitle.${split}`)" flush>
            <template #actions>
              <span class="text-caption text-muted max-md:hidden">{{ t('reports.funnel.splitBy') }}</span>
              <UiSegmented v-model="by" size="sm" class="max-md:w-full max-md:[&>button]:h-10 max-md:[&>button]:flex-1" :label="t('reports.funnel.splitBy')" :options="bys" />
              <ReportChip v-if="groups.length > 1" v-model="picked" :label="t('reports.funnel.show')" :options="pickOptions" />
            </template>
            <p v-if="!groups.length" class="px-4 py-3 text-muted">{{ t('reports.empty.title') }}</p>
            <div v-else-if="phone" class="px-4"><ReportRows :rows="phoneRows" :label="t(`reports.funnel.tableTitle.${split}`)" /></div>
            <UiTable v-else class="!rounded-none !border-0 [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t(`reports.funnel.tableTitle.${split}`)" :columns="columns" :rows="rows">
              <template #cell-name="{ row }"><bdi class="font-semibold">{{ row.name }}</bdi></template>
              <template v-for="s in (['confirmed', 'shipped', 'delivered'] as const)" :key="s" #[`cell-${s}`]="{ row }"><span class="block">{{ row[s] }}</span><span class="block text-caption font-normal text-muted"><bdi>{{ pct(shareOf(row.stages[s], row.stages.placed)) }}</bdi></span></template>
              <template #cell-rate="{ row }"><bdi class="font-semibold" :class="{ 'text-danger': row.high }">{{ row.rate }}</bdi></template>
            </UiTable>
            <div class="max-md:px-4"><ReportMore :left="left" @more="more" /></div>
          </UiCard>
        </div>
      </template>
    </ReportBody>
  </ReportsFrame>
</template>
