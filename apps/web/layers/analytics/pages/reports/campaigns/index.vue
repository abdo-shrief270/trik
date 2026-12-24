<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from '../../../components/ReportFacts.vue'
import type { ReportKpi } from '../../../components/ReportKpis.vue'
import type { ReportRow } from '../../../components/ReportRows.vue'
import { formatUsd, shareOf } from '../../../utils/reports'

/**
 * Campaign results (W25, #144): every campaign started in the period, what it reached and what it cost. A row opens what it
 * brought back in the end panel (`?campaign=<id>`: a link to one campaign's results).
 */
type Summary = components['schemas']['CampaignResultSummary']

const { t, num, pct, count, locale } = useReportText()
const route = useRoute()
const router = useRouter()
const { range, key, days, last90 } = useReportRange()
const phone = usePhone()

/** `totals`: the whole period, counted by the API and sent with the first page. */
interface Page { rows: Summary[]; next: string | null; totals?: components['schemas']['CampaignResultTotals'] }
const ask = async (cursor?: string) => {
  const res = await useApi().GET('/analytics/campaigns', { params: { ...inWorkspace(), query: { ...range.value, ...(cursor ? { cursor } : {}) } } })
  return { ...res, data: res.data ? { data: { rows: res.data.data, next: res.data.meta.next_cursor ?? null, totals: res.data.meta.totals } satisfies Page } : undefined }
}
const report = useReport<Page>('campaigns', () => ask(), [key])
// the pages after the first belong to one answer of the first: other days or another workspace start again
const further = shallowRef<Page & { of: Page | null }>({ of: null, rows: [], next: null })
const first = computed(() => report.data.value)
const later = computed(() => (first.value && further.value.of === first.value ? further.value : null))
const data = computed(() => (first.value ? (later.value ? [...first.value.rows, ...later.value.rows] : first.value.rows) : null))
const next = computed(() => (later.value ? later.value.next : first.value?.next ?? null))
const loadingMore = ref(false)
const moreFailed = ref(false)
watch(first, () => { loadingMore.value = false; moreFailed.value = false })
async function more() {
  const [of, cursor] = [first.value, next.value]
  if (!of || !cursor || loadingMore.value) return
  loadingMore.value = true
  moreFailed.value = false
  try {
    const page = (await call(ask(cursor))).data
    if (first.value !== of) return
    const known = new Set(data.value!.map((c) => c.campaign_id))
    further.value = { of, rows: [...(later.value?.rows ?? []), ...page.rows.filter((c) => !known.has(c.campaign_id))], next: page.next }
  } catch {
    if (first.value === of) moreFailed.value = true
  } finally {
    if (first.value === of) loadingMore.value = false
  }
}
const picked = computed(() => (typeof route.query.campaign === 'string' && /^[0-9a-f-]{36}$/i.test(route.query.campaign) ? route.query.campaign : null))
const panel = ref(!!picked.value)
function pick(id: string | null) {
  panel.value = !!id
  void router.replace({ query: { ...route.query, campaign: id ?? undefined } })
}
const usd = (m: number) => formatUsd(m, locale.value)
const TONE = { draft: 'mute', scheduled: 'info', sending: 'info', completed: 'ok', cancelled: 'mute', failed: 'bad' } as const
const list = computed(() => data.value ?? [])
/** Every campaign of the period, counted by the API: the list is a page of them. */
const total = computed(() => { const all = report.data.value?.totals; return { n: all?.campaigns ?? 0, sent: all?.sent ?? 0, delivered: all?.delivered ?? 0, read: all?.read ?? 0, cost: all?.cost_micros ?? 0 } })
const kpis = computed<ReportKpi[]>(() => [
  { id: 'sent', label: t('reports.campaigns.sent'), value: total.value.sent, hint: count('campaigns', total.value.n) },
  { id: 'delivered', label: t('reports.campaigns.delivered'), value: pct(shareOf(total.value.delivered, total.value.sent)), hint: count('messages', total.value.delivered) },
  { id: 'read', label: t('reports.campaigns.read'), value: pct(shareOf(total.value.read, total.value.delivered)), hint: t('reports.campaigns.ofDelivered', { n: num(total.value.read) }) },
  { id: 'cost', label: t('reports.campaigns.cost'), value: usd(total.value.cost) },
])
const columns = computed(() => [
  { id: 'name', label: t('reports.campaigns.campaign') },
  { id: 'status', label: t('reports.campaigns.status') },
  { id: 'started', label: t('reports.campaigns.started'), class: 'whitespace-nowrap' },
  { id: 'sent', label: t('reports.campaigns.sent'), numeric: true },
  { id: 'delivered', label: t('reports.campaigns.delivered'), numeric: true },
  { id: 'read', label: t('reports.campaigns.read'), numeric: true },
  { id: 'cost', label: t('reports.campaigns.cost'), numeric: true },
])
const dash = (c: Summary, text: string) => (c.started_at ? text : '—')
const lines = computed(() => list.value.map((c) => ({
  id: c.campaign_id, name: c.name, kind: c.template_category ? t(`costs.category.${c.template_category}`, c.template_category) : '', status: c.status as Summary['status'] | null, started: c.started_at ? formatDate(c.started_at, locale.value) : '—',
  sent: dash(c, num(c.sent)), delivered: dash(c, num(c.delivered)), deliveredShare: c.started_at ? pct(shareOf(c.delivered, c.sent)) : '', read: dash(c, num(c.read)), readShare: c.started_at ? pct(shareOf(c.read, c.delivered)) : '', cost: dash(c, usd(c.cost_micros)),
})))
const rows = computed(() => (lines.value.length > 1 ? [...lines.value, { id: 'all', name: count('campaigns', total.value.n), kind: '', status: null, started: ' ', sent: num(total.value.sent), delivered: num(total.value.delivered), deliveredShare: pct(shareOf(total.value.delivered, total.value.sent)), read: num(total.value.read), readShare: pct(shareOf(total.value.read, total.value.delivered)), cost: usd(total.value.cost) }] : lines.value))
const phoneRows = computed<ReportRow[]>(() => lines.value.map((l) => ({
  id: l.id, title: l.name, sub: [l.kind, l.started === '—' ? '' : l.started].filter(Boolean).join(' · '), end: l.cost, chip: { tone: TONE[l.status!], text: t(`campaigns.status.${l.status}`) },
  facts: l.deliveredShare ? [{ label: t('reports.campaigns.sent'), value: l.sent }, { label: t('reports.campaigns.delivered'), value: `${l.delivered} · ${l.deliveredShare}` }, { label: t('reports.campaigns.read'), value: `${l.read} · ${l.readShare}` }] : [],
})))
const totals = computed<ReportFact[]>(() => [
  { id: 'sent', label: t('reports.campaigns.sent'), value: num(total.value.sent) }, { id: 'delivered', label: t('reports.campaigns.delivered'), value: num(total.value.delivered), note: pct(shareOf(total.value.delivered, total.value.sent)) },
  { id: 'read', label: t('reports.campaigns.read'), value: num(total.value.read), note: pct(shareOf(total.value.read, total.value.delivered)) }, { id: 'cost', label: t('reports.campaigns.cost'), value: usd(total.value.cost) },
])
/** A link may name a campaign that did not start in these days: its results still show, above the list. */
const elsewhere = computed(() => !!picked.value && !!data.value && !data.value.some((c) => c.campaign_id === picked.value))
</script>

<template>
  <ReportsFrame v-model:aside-open="panel" report="campaigns" help="reports-campaigns" :sub="t('reports.sub.campaigns')" export-as="campaigns" :aside-label="t('reports.campaigns.one')">
    <ReportBody :report="report">
      <template v-if="data">
        <div class="space-y-4">
          <UiCard v-if="phone && elsewhere && picked" :title="t('reports.campaigns.one')"><CampaignResults :id="picked" inline /></UiCard>
          <UiCard v-if="!data.length">
            <UiEmptyState variant="filtered" icon="megaphone" :title="t('reports.empty.title')" :body="t('reports.empty.campaigns')"><UiButton v-if="days < 90" variant="secondary" size="sm" @click="last90">{{ t('reports.range.90d') }}</UiButton></UiEmptyState>
          </UiCard>
          <template v-else>
            <ReportKpis :items="kpis" :label="t('reports.tabs.campaigns')" />
            <section v-if="phone" :aria-label="t('reports.campaigns.title')">
              <h2 class="font-semibold">{{ t('reports.campaigns.title') }}</h2>
              <p class="text-caption text-muted">{{ t('reports.campaigns.pick') }}</p>
              <ReportRows class="mt-2 border-y border-line-soft" :rows="phoneRows" :label="t('reports.campaigns.title')" pick :current="picked" @pick="(id) => pick(id === picked ? null : id)">
                <template #open="{ row }"><CampaignResults :id="row.id" inline /></template>
              </ReportRows>
              <UiCard v-if="lines.length > 1" class="mt-4" :title="count('campaigns', total.n)"><ReportFacts :items="totals" /></UiCard>
            </section>
            <UiCard v-else class="min-w-0 overflow-hidden" flush :title="t('reports.campaigns.title')" :description="t('reports.campaigns.pick')">
              <UiTable class="!rounded-none !border-0 [&_[data-row-key=all]]:cursor-default [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t('reports.campaigns.title')" :columns="columns" :rows="rows" clickable :current="picked" @row-click="(r) => r.id !== 'all' && pick(r.id)">
                <template #cell-name="{ row }">
                  <bdi v-if="row.id === 'all'">{{ row.name }}</bdi>
                  <button v-else type="button" class="relative block max-w-72 text-start font-semibold hit-44 hover:text-indigo" :aria-expanded="picked === row.id" @click="pick(row.id)"><span class="line-clamp-2"><bdi>{{ row.name }}</bdi></span><span class="block text-caption font-normal text-muted">{{ row.kind }}</span></button>
                </template>
                <template #cell-status="{ row }"><UiChip v-if="row.status" :tone="TONE[row.status]">{{ t(`campaigns.status.${row.status}`) }}</UiChip><template v-else>{{ ' ' }}</template></template>
                <template #cell-delivered="{ row }"><span class="block">{{ row.delivered }}</span><span v-if="row.deliveredShare" class="block text-caption font-normal text-muted"><bdi>{{ row.deliveredShare }}</bdi></span></template>
                <template #cell-read="{ row }"><span class="block">{{ row.read }}</span><span v-if="row.readShare" class="block text-caption font-normal text-muted"><bdi>{{ row.readShare }}</bdi></span></template>
                <template #cell-cost="{ row }"><bdi>{{ row.cost }}</bdi></template>
              </UiTable>
            </UiCard>
            <UiAlert v-if="moreFailed" tone="danger" live="polite">{{ t('reports.campaigns.moreFailed') }}</UiAlert>
            <UiPagination v-if="next" :loaded="data.length" has-more :loading="loadingMore" @load-more="more" />
          </template>
          <p class="text-caption text-muted">{{ t('reports.campaigns.automations') }} <NuxtLink to="/reports/costs" class="text-indigo hover:underline">{{ t('reports.tabs.costs') }}</NuxtLink></p>
        </div>
      </template>
    </ReportBody>
    <template v-if="picked && !phone" #aside><CampaignResults :id="picked" @close="pick(null)" /></template>
  </ReportsFrame>
</template>
