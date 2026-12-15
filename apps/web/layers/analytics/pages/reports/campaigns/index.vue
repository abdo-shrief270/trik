<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../../ui/components/UiTable.vue'
import { campaignTone } from '../../../../campaigns/utils/campaigns'
import { formatUsd, shareOf } from '../../../utils/reports'

/** Campaign results (#144): every campaign started in the period, what it reached and what it cost. A row opens its results. */
type Summary = components['schemas']['CampaignResultSummary']

const { t, locale } = useI18n()
const session = useSessionStore()
const { range, key } = useReportRange()

const { data, status, error, refresh } = useAsyncData(
  () => `report-campaigns:${session.workspaceId}`,
  async (): Promise<Summary[]> => (await call(useApi().GET('/analytics/campaigns', { params: { ...inWorkspace(), query: { ...range.value } } }))).data,
  { watch: [() => session.workspaceId, key] },
)
const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const num = (n?: number | null) => formatNumber(n, locale.value)
const pct = (v?: number | null) => (v == null ? '–' : formatPercent(v, locale.value))
const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('reports.campaigns.campaign'), primary: true },
  { id: 'status', label: t('reports.campaigns.status') },
  { id: 'started', label: t('reports.campaigns.started'), class: 'whitespace-nowrap' },
  { id: 'sent', label: t('reports.campaigns.sent'), numeric: true },
  { id: 'delivered', label: t('reports.campaigns.delivered'), numeric: true },
  { id: 'read', label: t('reports.campaigns.read'), numeric: true },
  { id: 'cost', label: t('reports.campaigns.cost'), numeric: true },
])
const rows = computed(() => (data.value ?? []).map((c) => ({
  id: c.campaign_id, name: c.name, status: c.status, started: c.started_at ? formatDate(c.started_at, locale.value, 'medium') : '–', sent: num(c.sent),
  delivered: `${num(c.delivered)} · ${pct(shareOf(c.delivered, c.sent))}`, read: `${num(c.read)} · ${pct(shareOf(c.read, c.delivered))}`, cost: formatUsd(c.cost_micros, locale.value),
})))
const total = computed(() => (data.value ?? []).reduce((a, c) => ({ sent: a.sent + c.sent, delivered: a.delivered + c.delivered, read: a.read + c.read, cost: a.cost + c.cost_micros }), { sent: 0, delivered: 0, read: 0, cost: 0 }))
</script>

<template>
  <ReportsFrame report="campaigns" help="reports-campaigns">
    <div v-if="status === 'pending' && !data" aria-busy="true"><UiSkeleton class="h-72 w-full !rounded-card" /></div>
    <UiErrorState
      v-else-if="status === 'error'"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />
    <template v-else-if="data">
      <UiCard v-if="!data.length">
        <UiEmptyState variant="filtered" icon="megaphone" :title="t('reports.empty.title')" :body="t('reports.empty.campaigns')" />
      </UiCard>
      <template v-else>
        <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4" :class="{ 'opacity-60': status === 'pending' }">
          <UiStat :label="t('reports.campaigns.sent')" :value="num(total.sent)" :hint="t('reports.campaigns.count', { n: num(data.length) })" />
          <UiStat :label="t('reports.campaigns.delivered')" :value="pct(shareOf(total.delivered, total.sent))" :hint="num(total.delivered)" />
          <UiStat :label="t('reports.campaigns.read')" :value="pct(shareOf(total.read, total.delivered))" :hint="num(total.read)" />
          <UiStat :label="t('reports.campaigns.cost')" :value="formatUsd(total.cost, locale)" />
        </div>
        <UiCard class="mt-6 min-w-0 overflow-hidden" flush :title="t('reports.campaigns.title')" :class="{ 'opacity-60': status === 'pending' }">
          <UiTable class="!rounded-none !border-0" :caption="t('reports.campaigns.title')" :columns="columns" :rows="rows" stack :stack-below="760" :row-to="(r) => `/reports/campaigns/${r.id}`">
            <template #cell-name="{ row }"><bdi>{{ row.name }}</bdi></template>
            <template #cell-status="{ row }"><UiBadge :tone="campaignTone(row.status)">{{ t(`campaigns.status.${row.status}`) }}</UiBadge></template>
          </UiTable>
        </UiCard>
        <p class="mt-4 text-caption text-muted">{{ t('reports.campaigns.note') }}</p>
      </template>
    </template>
  </ReportsFrame>
</template>
