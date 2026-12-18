<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { durationUnit } from '../../utils/reports'

/**
 * Agent performance (#143): who answered how many customers, how fast, and how many orders they confirmed.
 * Supervisors, admins and owners see the team; an agent sees only their own numbers (`scope: own`), as a short
 * personal summary rather than a one-row table.
 */
type Report = components['schemas']['AgentPerformanceReport']

const { t, locale } = useI18n()
const session = useSessionStore()
const { currency } = useWorkspaceSettings()
const { range, key } = useReportRange()

const { data, status, error, refresh } = useAsyncData(
  () => `report-agents:${session.workspaceId}`,
  async (): Promise<Report> => (await call(useApi().GET('/analytics/agents', { params: { ...inWorkspace(), query: { ...range.value } } }))).data,
  { watch: [() => session.workspaceId, key] },
)
const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const num = (n?: number | null) => formatNumber(n, locale.value)
const time = (seconds?: number | null) => {
  const d = durationUnit(seconds)
  return d ? t(`reports.duration.${d.unit}`, { n: formatNumber(d.n, locale.value, { maximumFractionDigits: 1 }) }) : '–'
}
// null: another agent's revenue, hidden without team.commission.view_all (owner decision 2026-12-18)
const money = (minor: number | null) => (minor === null ? '—' : formatMoney({ amount: minor, currency: currency.value }, locale.value))
const own = computed(() => data.value?.scope === 'own')
const me = computed(() => (own.value ? data.value?.agents[0] ?? null : null))
const agents = computed(() => [...(data.value?.agents ?? [])].sort((a, b) => b.conversations_handled - a.conversations_handled))
const idle = computed(() => agents.value.every((a) => !a.conversations_handled && !a.confirmations && !a.resolved && !a.first_responses))

const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('reports.agents.agent'), primary: true },
  { id: 'handled', label: t('reports.agents.handled'), numeric: true },
  { id: 'first', label: t('reports.agents.firstResponse'), numeric: true },
  { id: 'resolved', label: t('reports.agents.resolved'), numeric: true },
  { id: 'missed', label: t('reports.agents.missed'), numeric: true },
  { id: 'confirmations', label: t('reports.agents.confirmations'), numeric: true },
])
const rows = computed(() => agents.value.map((a) => ({
  id: a.user_id, name: a.name ?? t('reports.agents.unnamed'), handled: num(a.conversations_handled), first: time(a.first_response_median_seconds), resolved: num(a.resolved),
  resolution: time(a.resolution_median_seconds), closedIn: a.resolution_median_seconds !== null, missed: a.targets_missed, confirmations: num(a.confirmations), revenue: money(a.confirmed_revenue_minor),
})))
</script>

<template>
  <ReportsFrame report="agents" help="reports-agents" :subtitle="own ? t('reports.sub.agentsOwn') : undefined">
    <div v-if="status === 'pending' && !data" aria-busy="true"><UiSkeleton class="h-72 w-full !rounded-card" /></div>
    <UiErrorState
      v-else-if="status === 'error'"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <template v-else-if="data">
      <!-- An agent: their own numbers, and a plain word on why there is nobody else here -->
      <template v-if="own">
        <UiAlert tone="info" icon="eye" :title="t('reports.agents.own.title')" class="mb-6">{{ t('reports.agents.own.body') }}</UiAlert>
        <UiCard v-if="!me || idle">
          <UiEmptyState variant="filtered" icon="inbox" :title="t('reports.agents.own.emptyTitle')" :body="t('reports.agents.own.emptyBody')" />
        </UiCard>
        <div v-else :class="{ 'opacity-60': status === 'pending' }">
          <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
            <UiStat :label="t('reports.agents.handled')" :value="num(me.conversations_handled)" :hint="t('reports.agents.messages', { n: num(me.messages_sent) })" />
            <UiStat :label="t('reports.agents.firstResponse')" :value="time(me.first_response_median_seconds)" :hint="t('reports.agents.firstHint', { n: num(me.first_responses) })">
              <template #help><UiHelp :title="t('reports.agents.firstResponse')" :text="t('reports.agents.medianHelp')" :href="helpUrl('reports-agents', locale)" /></template>
            </UiStat>
            <UiStat :label="t('reports.agents.resolved')" :value="num(me.resolved)" :hint="t('reports.agents.resolutionHint', { v: time(me.resolution_median_seconds) })" />
            <UiStat :label="t('reports.agents.confirmations')" :value="num(me.confirmations)" :hint="money(me.confirmed_revenue_minor)" />
          </div>
          <p v-if="me.targets_missed > 0" class="mt-4 flex items-start gap-2 text-sm text-warning"><UiIcon name="clock" :size="16" class="mt-0.5 shrink-0" />{{ t('reports.agents.own.missed', { n: num(me.targets_missed) }) }}</p>
        </div>
      </template>

      <!-- The team -->
      <template v-else>
        <UiCard v-if="!agents.length || idle">
          <UiEmptyState variant="filtered" icon="user" :title="t('reports.empty.title')" :body="t('reports.empty.agents')" />
        </UiCard>
        <UiCard v-else class="min-w-0 overflow-hidden" flush :title="t('reports.agents.title')" :class="{ 'opacity-60': status === 'pending' }">
          <template #help><UiHelp :title="t('reports.agents.firstResponse')" :text="t('reports.agents.medianHelp')" :href="helpUrl('reports-agents', locale)" /></template>
          <UiTable class="!rounded-none !border-0" :caption="t('reports.agents.title')" :columns="columns" :rows="rows" stack :stack-below="820">
            <template #cell-name="{ row }"><span class="inline-flex items-center gap-2"><UiAvatar :id="row.id" :name="row.name" size="sm" /><bdi class="whitespace-nowrap font-semibold">{{ row.name }}</bdi></span></template>
            <!-- two quiet second lines instead of two more columns: how long closing took, and what the confirmed orders are worth -->
            <template #cell-resolved="{ row }"><span class="block">{{ row.resolved }}</span><span v-if="row.closedIn" class="block text-caption text-muted">{{ t('reports.agents.resolutionHint', { v: row.resolution }) }}</span></template>
            <template #cell-confirmations="{ row }"><span class="block">{{ row.confirmations }}</span><span class="block text-caption text-muted">{{ row.revenue }}</span></template>
            <template #cell-missed="{ row }"><span :class="{ 'font-semibold text-warning': row.missed > 0 }">{{ num(row.missed) }}</span></template>
          </UiTable>
        </UiCard>
        <p class="mt-4 text-caption text-muted">{{ t('reports.agents.note') }}</p>
      </template>
    </template>
  </ReportsFrame>
</template>
