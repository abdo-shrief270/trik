<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from '../../components/ReportFacts.vue'
import type { ReportKpi } from '../../components/ReportKpis.vue'
import { adTotals, losingAd, missingRates, safeHttps } from '../../utils/charts'
import { shareOf } from '../../utils/reports'

/**
 * Ads (W27, #222, #224): which ad or post started conversations, the orders it brought, what it cost and what came back,
 * then the spend day by day. The end panel holds the ad accounts and the exchange rates; on a phone they follow the list.
 */
type Report = components['schemas']['AdResults']
type Ad = Report['ads'][number]
type Spend = components['schemas']['AdSpendRow']
type Platform = Spend['platform']

const { t, num, pct, money, round, day, count, isolate, locale } = useReportText()
const { can } = usePermissions()
const { range, key, days, last90 } = useReportRange({ max: 92 })
const phone = usePhone()
const tight = useTight(true)
const session = useSessionStore()

const report = useReport<Report>('ads', () => useApi().GET('/analytics/ads', { params: { ...inWorkspace(), query: { ...range.value } } }), [key])
const { data } = report
const reload = ref(0)
const accounts = useReportExtra('ad-accounts', () => true, () => useApi().GET('/profit/ad-accounts', { params: inWorkspace() }), [reload], true)
const fx = useReportExtra('fx-rates', () => true, () => useApi().GET('/profit/fx-rates', { params: inWorkspace() }), [reload], true)
const cur = computed(() => data.value?.currency ?? 'EGP')

// daily spend: pages of rows, one platform or all
const platform = ref('')
const spend = ref<Spend[]>([])
const cursor = ref<string | null>(null)
const loadingSpend = ref(false)
const spendFailed = ref(false)
let run = 0
async function loadSpend(next = false) {
  const mine = ++run
  loadingSpend.value = true
  spendFailed.value = false
  if (!next) { spend.value = []; cursor.value = null }
  try {
    const res = await call(useApi().GET('/profit/ad-spend', { params: { ...inWorkspace(), query: { ...range.value, per_page: 20, ...(platform.value ? { platform: platform.value as Platform } : {}), ...(next && cursor.value ? { cursor: cursor.value } : {}) } } }))
    if (mine !== run) return
    spend.value = next ? [...spend.value, ...res.data] : res.data
    cursor.value = res.meta.next_cursor ?? null
  } catch {
    if (mine === run) spendFailed.value = true
  } finally {
    if (mine === run) loadingSpend.value = false
  }
}
watch([key, platform, () => session.workspaceId], () => void loadSpend(), { immediate: true })
// an ad account was read, a day was typed: the first page again, under it what was read already
useLive('profit', async () => {
  const mine = run
  if (loadingSpend.value) return
  const res = await call(useApi().GET('/profit/ad-spend', { params: { ...inWorkspace(), query: { ...range.value, per_page: 20, ...(platform.value ? { platform: platform.value as Platform } : {}) } } }))
  if (mine !== run) return
  if (spend.value.length <= res.data.length) cursor.value = res.meta.next_cursor ?? null
  spend.value = firstPageOver(spend.value, res.data, !!res.meta.next_cursor)
}, { gap: 5_000 })
function changed() {
  reload.value++
  void report.refresh()
  void loadSpend()
}

// the list of ads
const only = ref('')
const sort = ref('spend')
const title = (a: Ad) => a.ad_name ?? a.headline ?? t('reports.ads.unnamed', { id: a.ad_id })
const platformName = (p: string | null) => (p ? t(`reports.ads.platform.${p}`, p) : '–')
const platformsHere = computed(() => [...new Set((data.value?.ads ?? []).map((a) => a.platform).filter((p): p is string => !!p))])
const SORTS: Record<string, (a: Ad) => number> = { spend: (a) => a.spend, roas: (a) => a.roas ?? -1, orders: (a) => a.delivered_orders, chats: (a) => a.conversations }
const list = computed(() => (data.value?.ads ?? []).filter((a) => !only.value || a.platform === only.value).sort((a, b) => SORTS[sort.value]!(b) - SORTS[sort.value]!(a) || b.conversations - a.conversations))
const { shown, left, more } = useMore(() => list.value, 25, () => `${key.value}${only.value}${sort.value}`)
const total = computed(() => adTotals(list.value))
const overall = computed(() => adTotals(data.value?.ads ?? []))
const kpis = computed<ReportKpi[]>(() => {
  const s = overall.value
  const n = accounts.data.value?.data.length ?? 0
  return [
    { id: 'spend', label: t('reports.ads.spend'), value: round(s.spend, cur.value), hint: [n ? count('accounts', n) : '', s.complete ? '' : t('reports.ads.incomplete')].filter(Boolean).join(' · ') || undefined },
    { id: 'chats', label: t('reports.ads.conversations'), value: s.conversations, hint: s.perConversation === null ? undefined : t('reports.ads.perChat', { v: money(s.perConversation, cur.value) }) },
    { id: 'delivered', label: t('reports.ads.delivered'), value: s.delivered, hint: s.perDelivered === null ? undefined : t('reports.ads.perDelivered', { v: money(s.perDelivered, cur.value) }) },
    { id: 'roas', label: t('reports.ads.roas'), value: s.roas === null ? '–' : num(s.roas, 2), hint: [t('reports.ads.roasHint', { v: round(s.paidRevenue, cur.value) }), s.complete ? '' : t('reports.ads.incomplete')].filter(Boolean).join(' · ') },
  ]
})
/** 1 back for every 1 spent is where an ad stops costing more than it sells (before the products' own cost). */
const roasTone = (r: number | null) => (r === null ? 'default' : r < 1 ? 'danger' : r >= 4 ? 'success' : 'default')
const loser = computed(() => [...(data.value?.ads ?? [])].filter(losingAd).sort((a, b) => b.spend - a.spend)[0] ?? null)
const amount = (minor: number) => num(minorToMajor(minor, cur.value), 0)
interface Line { id: string; ad: Ad | null; name: string; campaign: string; chats: string; orders: string; ordersShare: string; delivered: string; deliveredShare: string; revenue: string; spend: string; complete: boolean; roas: string; tone: 'default' | 'danger' | 'success'; per: string }
const lines = computed<Line[]>(() => {
  const rows: Line[] = shown.value.map((a) => ({
    id: `${a.platform ?? ''}:${a.ad_id}`, ad: a, name: title(a), campaign: a.campaign_name ?? t('reports.ads.noCampaign'), chats: num(a.conversations), orders: num(a.orders), ordersShare: a.conversations ? t('reports.ads.ofChats', { p: pct(shareOf(a.orders, a.conversations), 0) }) : '',
    delivered: num(a.delivered_orders), deliveredShare: a.orders ? t('reports.ads.ofOrders', { p: pct(shareOf(a.delivered_orders, a.orders), 0) }) : '', revenue: amount(a.delivered_revenue), spend: a.spend || !a.spend_complete ? amount(a.spend) : t('reports.ads.noSpend'), complete: a.spend_complete,
    roas: a.roas === null ? '—' : num(a.roas, 2), tone: roasTone(a.roas), per: a.cost_per_delivered === null ? '—' : amount(a.cost_per_delivered),
  }))
  const s = total.value
  if (list.value.length > 1) rows.push({ id: 'all', ad: null, name: count('ads', list.value.length), campaign: '', chats: num(s.conversations), orders: num(s.orders), ordersShare: '', delivered: num(s.delivered), deliveredShare: '', revenue: amount(s.revenue), spend: amount(s.spend), complete: s.complete, roas: s.roas === null ? '—' : num(s.roas, 2), tone: 'default', per: s.perDelivered === null ? '—' : amount(s.perDelivered) })
  return rows
})
const inCur = (k: string) => `${t(k)} (${currencyLabel(cur.value, locale.value)})`
const columns = computed(() => [
  { id: 'name', label: t('reports.ads.ad') }, { id: 'platform', label: t('reports.ads.form.platform') }, { id: 'chats', label: t('reports.ads.chats'), numeric: true }, { id: 'orders', label: t('reports.dash.orders'), numeric: true }, { id: 'delivered', label: t('reports.funnel.stage.delivered'), numeric: true },
  { id: 'revenue', label: inCur('reports.ads.revenue'), numeric: true }, { id: 'spend', label: inCur('reports.ads.spendShort'), numeric: true }, { id: 'roas', label: t('reports.ads.roas'), numeric: true }, { id: 'per', label: t('reports.ads.costPer'), numeric: true },
])
const allFacts = computed<ReportFact[]>(() => { const l = lines.value.at(-1)!; return [{ id: 'c', label: t('reports.ads.chats'), value: l.chats }, { id: 'o', label: t('reports.dash.orders'), value: l.orders }, { id: 'd', label: t('reports.funnel.stage.delivered'), value: l.delivered }, { id: 'r', label: inCur('reports.ads.revenue'), value: l.revenue }, { id: 's', label: inCur('reports.ads.spendShort'), value: l.spend }, { id: 'x', label: t('reports.ads.roas'), value: l.roas }, { id: 'p', label: t('reports.ads.costPer'), value: l.per }] })
const platformOptions = computed(() => [{ value: '', label: t('reports.ads.allPlatforms') }, ...platformsHere.value.map((p) => ({ value: p, label: platformName(p) }))])
const sortOptions = computed(() => Object.keys(SORTS).map((s) => ({ value: s, label: t(`reports.ads.sort.${s}`) })))

const spendPlatforms = computed(() => [{ value: '', label: t('reports.all') }, ...(['meta', 'tiktok', 'google', 'snapchat', 'other'] as const).map((p) => ({ value: p as string, label: platformName(p) }))])
const path = (r: Spend) => [r.campaign_name ?? r.campaign_id, r.adset_name ?? r.adset_id, r.ad_name ?? r.ad_id].filter(Boolean).map(isolate).join(' › ')
const counted = (r: Spend) => (!r.counted ? { tone: 'mute' as const, text: t('reports.ads.counted.no') } : r.spend_converted === null ? { tone: 'warn' as const, text: t('reports.ads.counted.rate') } : { tone: 'ok' as const, text: t('reports.ads.counted.yes') })
const spendColumns = computed(() => [
  { id: 'day', label: t('results.day'), class: 'whitespace-nowrap' }, { id: 'platform', label: t('reports.ads.form.platform') }, { id: 'path', label: t('reports.ads.path') }, { id: 'spend', label: t('reports.ads.spendShort'), numeric: true, class: 'whitespace-nowrap' }, { id: 'converted', label: t('reports.ads.inCurrency', { currency: currencyLabel(cur.value, locale.value) }), numeric: true },
  { id: 'impressions', label: t('reports.ads.impressions'), numeric: true }, { id: 'clicks', label: t('reports.ads.clicks'), numeric: true }, { id: 'source', label: t('reports.ads.source') }, { id: 'counted', label: t('reports.ads.inProfit') },
])
const missing = computed(() => missingRates(spend.value.filter((r) => r.counted)))
const importing = ref(false)
const panel = ref(false)
const fxRates = computed(() => fx.data.value?.data ?? [])
</script>

<template>
  <ReportsFrame v-model:aside-open="panel" report="ads" :max-days="92" :sub="t('reports.sub.ads')" :aside-label="t('reports.ads.accounts')">
    <ReportBody :report="report">
      <div v-if="data" class="space-y-4">
        <ReportKpis v-if="data.ads.length" :items="kpis" :label="t('reports.tabs.ads')">
          <template #help-roas><UiHelp :title="t('reports.ads.roas')" :text="t('reports.ads.roasHelp')" /></template>
        </ReportKpis>
        <UiCard v-else>
          <UiEmptyState variant="filtered" icon="megaphone" :title="t('reports.ads.empty')" :body="t('reports.ads.emptyBody')"><UiButton v-if="days < 90" variant="secondary" size="sm" @click="last90">{{ t('reports.range.90d') }}</UiButton></UiEmptyState>
        </UiCard>
        <UiAlert v-if="loser" tone="danger"><b class="font-semibold"><bdi>{{ title(loser) }}</bdi></b> {{ t('reports.ads.loser', { v: num(loser.roas, 2), chats: num(loser.conversations), n: num(loser.delivered_orders) }) }}</UiAlert>

        <UiCard v-if="data.ads.length" flush class="overflow-hidden max-md:!border-0 max-md:[&>header]:px-0" :title="t('reports.ads.results')" :description="t('reports.ads.resultsSub')">
          <template #actions><ReportChip v-if="platformsHere.length > 1" v-model="only" bare :label="t('reports.ads.form.platform')" :options="platformOptions" /><ReportChip v-model="sort" :label="t('reports.ads.sortLabel')" :options="sortOptions" /></template>
          <ReportRows
            v-if="tight"
            class="md:px-4"
            :label="t('reports.ads.results')"
            :rows="lines.filter((l) => l.ad).map((l) => ({ id: l.id, title: l.name, sub: `${isolate(l.campaign)} · ${platformName(l.ad!.platform)}`, end: l.roas, endNote: t('reports.ads.roas'), endTone: l.tone, facts: [{ label: t('reports.ads.chats'), value: l.chats }, { label: t('reports.dash.orders'), value: l.orders }, { label: t('reports.funnel.stage.delivered'), value: l.delivered }], line: l.ad!.spend ? t('reports.ads.line', { r: l.revenue, s: l.spend, p: l.per }) : t('reports.ads.lineFree', { r: l.revenue }), chip: l.complete ? undefined : { tone: 'warn', text: t('reports.ads.incomplete') } }))"
          />
          <UiTable v-else class="!rounded-none !border-0 [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t('reports.ads.results')" :columns="columns" :rows="lines">
            <template #cell-name="{ row }"><span class="block max-w-60 min-w-32"><a v-if="row.ad && safeHttps(row.ad.source_url)" :href="safeHttps(row.ad.source_url)" target="_blank" rel="noopener noreferrer" class="font-semibold hover:text-indigo hover:underline"><span class="line-clamp-2 break-words"><bdi>{{ row.name }}</bdi></span><span class="sr-only">{{ t('ui.newTab') }}</span></a><span v-else class="line-clamp-2 font-semibold break-words"><bdi>{{ row.name }}</bdi></span><span class="block truncate text-caption font-normal text-muted"><bdi>{{ row.campaign }}</bdi></span></span></template>
            <template #cell-platform="{ row }"><span v-if="row.ad" class="flex flex-wrap gap-1"><UiChip>{{ platformName(row.ad.platform) }}</UiChip><UiChip v-if="row.ad.source_type === 'post'" tone="out">{{ t('reports.ads.post') }}</UiChip></span><template v-else>{{ ' ' }}</template></template>
            <template #cell-orders="{ row }">{{ row.orders }}<span class="block text-caption whitespace-nowrap text-muted">{{ row.ordersShare }}</span></template>
            <template #cell-delivered="{ row }">{{ row.delivered }}<span class="block text-caption whitespace-nowrap text-muted">{{ row.deliveredShare }}</span></template>
            <template #cell-spend="{ row }">{{ row.spend }}<UiChip v-if="!row.complete" tone="warn" icon="alert" class="mt-0.5">{{ t('reports.ads.incomplete') }}</UiChip></template>
            <template #cell-roas="{ row }"><span class="font-semibold" :class="{ 'text-danger': row.tone === 'danger', 'text-success': row.tone === 'success' }">{{ row.roas }}</span></template>
          </UiTable>
          <ReportMore :left="left" @more="more" />
        </UiCard>
        <UiCard v-if="tight && list.length > 1" :title="count('ads', list.length)"><ReportFacts :items="allFacts" /></UiCard>

        <template v-if="phone"><AdReportAccounts :accounts="accounts.data.value?.data ?? null" :connectable="accounts.data.value?.meta?.can_connect !== false" :loading="accounts.pending.value" @changed="changed" /><FxRates :rates="fxRates" :currency="cur" :missing="missing" @changed="changed" /></template>

        <UiCard flush class="overflow-hidden" :title="t('reports.ads.daily')">
          <template #actions><ReportChip v-model="platform" :label="t('reports.ads.form.platform')" :options="spendPlatforms" /><UiButton v-if="can('profit.ad_spend.manage')" size="sm" variant="secondary" @click="importing = true"><UiIcon name="upload" :size="14" />{{ t('reports.ads.import.title') }}</UiButton></template>
          <div v-if="spendFailed && !spend.length" class="p-4"><UiErrorState compact :message="t('errors.generic')" @retry="loadSpend()" /></div>
          <div v-else-if="tight" class="px-4">
            <UiSkeletonRows v-if="loadingSpend && !spend.length" shape="list" class="py-3" />
            <p v-else-if="!spend.length" class="py-3 text-muted">{{ t('reports.ads.noDays') }}</p>
            <ReportRows v-else :label="t('reports.ads.daily')" :rows="spend.map((r) => ({ id: r.id, title: `${day(r.day)} · ${platformName(r.platform)}`, sub: path(r), end: money(r.spend, r.currency), chip: counted(r), line: t('reports.ads.dayLine', { i: num(r.impressions), c: num(r.clicks), s: t(`reports.ads.from.${r.source}`) }) }))" />
            <div v-if="cursor" class="py-3"><UiButton block variant="secondary" :loading="loadingSpend" @click="loadSpend(true)">{{ t('reports.ads.moreDays') }}</UiButton></div>
          </div>
          <UiTable v-else class="!rounded-none !border-0" :caption="t('reports.ads.daily')" :columns="spendColumns" :rows="spend" :loading="loadingSpend" :has-more="!!cursor" :loading-more="loadingSpend" @load-more="loadSpend(true)">
            <template #cell-day="{ row }">{{ day(row.day) }}</template>
            <template #cell-platform="{ row }">{{ platformName(row.platform) }}</template>
            <template #cell-path="{ row }"><span class="line-clamp-2 max-w-80 min-w-40 break-words" :title="path(row)"><bdi>{{ path(row) || '—' }}</bdi></span></template>
            <template #cell-spend="{ row }"><bdi>{{ money(row.spend, row.currency) }}</bdi></template>
            <template #cell-converted="{ row }"><span v-if="row.spend_converted === null" class="text-caption text-muted">{{ t('reports.ads.noRate') }}</span><template v-else>{{ amount(row.spend_converted) }}</template></template>
            <template #cell-impressions="{ row }">{{ num(row.impressions) }}</template>
            <template #cell-clicks="{ row }">{{ num(row.clicks) }}</template>
            <template #cell-source="{ row }"><UiChip>{{ t(`reports.ads.from.${row.source}`) }}</UiChip></template>
            <template #cell-counted="{ row }"><UiChip :tone="counted(row).tone">{{ counted(row).text }}</UiChip></template>
            <template #empty><p class="px-4 py-3 text-muted">{{ t('reports.ads.noDays') }}</p></template>
          </UiTable>
          <p class="border-t border-line px-4 py-2.5 text-caption text-muted">{{ t('reports.ads.newest') }}</p>
        </UiCard>
        <p class="text-caption text-muted">{{ t('reports.ads.note') }}</p>
      </div>
    </ReportBody>
    <AdSpendImport v-if="can('profit.ad_spend.manage')" v-model="importing" @imported="changed" />
    <template v-if="!phone && data" #aside>
      <UiEndPanel :title="t('reports.ads.panel')" :closable="false"><AdReportAccounts :accounts="accounts.data.value?.data ?? null" :connectable="accounts.data.value?.meta?.can_connect !== false" :loading="accounts.pending.value" @changed="changed" /><FxRates :rates="fxRates" :currency="cur" :missing="missing" @changed="changed" /></UiEndPanel>
    </template>
  </ReportsFrame>
</template>
