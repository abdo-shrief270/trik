<script setup lang="ts">
import type { components } from '~/types/api'
import { campaignTone } from '../../../../campaigns/utils/campaigns'
import type { ReportBar } from '../../../components/ReportBars.vue'
import { formatLocalEstimate, formatUsd, shareOf } from '../../../utils/reports'

/**
 * One campaign's results (#144): how far the message got (sent, delivered, read, replied), who opted out, and what
 * it brought back: the orders its recipients placed in the days after, their value, and the cost per order.
 */
type Result = components['schemas']['CampaignResult']

const { t, locale } = useI18n()
const route = useRoute()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()
const id = computed(() => String(route.params.id))
const days = ref('7')

const { data, status, error, refresh } = useAsyncData(
  () => `report-campaign:${session.workspaceId}:${id.value}`,
  async (): Promise<Result> => (await call(useApi().GET('/analytics/campaigns/{campaign}/results', { params: { ...inWorkspace(), path: { campaign: id.value }, query: { days: Number(days.value) } } }))).data,
  { watch: [() => session.workspaceId, id, days] },
)
const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const num = (n?: number | null) => formatNumber(n, locale.value)
const pct = (v?: number | null) => (v == null ? '–' : formatPercent(v, locale.value))
const dayOptions = computed(() => ['1', '3', '7', '14', '30'].map((d) => ({ value: d, label: t(`reports.campaigns.window.${pluralForm(Number(d), locale.value)}`, { n: d }) })))
const reach = computed<ReportBar[]>(() => {
  const r = data.value
  if (!r) return []
  return [
    { key: 'sent', label: t('reports.campaigns.sent'), value: r.sent, display: num(r.sent) },
    { key: 'delivered', label: t('reports.campaigns.delivered'), value: r.delivered, display: num(r.delivered), hint: pct(shareOf(r.delivered, r.sent)) },
    { key: 'read', label: t('reports.campaigns.read'), value: r.read, display: num(r.read), hint: pct(shareOf(r.read, r.delivered)) },
    { key: 'replied', label: t('reports.campaigns.replied'), value: r.replied, display: num(r.replied), hint: pct(shareOf(r.replied, r.delivered)) },
  ]
})
</script>

<template>
  <ReportsFrame report="campaigns" :ranged="false" no-export back-to="/reports/campaigns" help="reports-campaigns" :title="data?.name ?? t('reports.campaigns.one')" :subtitle="t('reports.campaigns.oneSub')">
    <template #actions>
      <UiButton v-if="enabled('campaigns') && can('campaigns.campaigns.view')" variant="ghost" :to="`/campaigns/${id}`">{{ t('reports.campaigns.open') }}<UiIcon name="chevronRight" :size="16" /></UiButton>
    </template>
    <template #filters>
      <UiSelect v-model="days" class="max-sm:w-full sm:w-64" :label="t('reports.campaigns.windowLabel')" :options="dayOptions" :hint="t('reports.campaigns.windowHint')" />
    </template>

    <div v-if="status === 'pending' && !data" aria-busy="true">
      <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4"><UiStat v-for="k in ['orders', 'revenue', 'cost', 'perOrder']" :key="k" :label="t(`reports.campaigns.${k}`)" loading /></div>
      <UiSkeleton class="mt-6 h-64 w-full !rounded-card" />
    </div>
    <UiErrorState
      v-else-if="status === 'error'"
      :title="loadError?.status === 404 ? t('reports.campaigns.missing') : undefined"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      :no-retry="loadError?.status === 404"
      support-to="/support"
      @retry="refresh()"
    />

    <template v-else-if="data">
      <p class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted">
        <UiBadge :tone="campaignTone(data.status)">{{ t(`campaigns.status.${data.status}`) }}</UiBadge>
        <span v-if="data.started_at">{{ t('reports.campaigns.startedOn', { at: formatDateTime(data.started_at, locale) }) }}</span>
        <span v-if="data.template_category">{{ t(`costs.category.${data.template_category}`, data.template_category) }}</span>
      </p>

      <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4" :class="{ 'opacity-60': status === 'pending' }">
        <UiStat :label="t('reports.campaigns.orders')" :value="num(data.orders)" :hint="t(`reports.campaigns.within.${pluralForm(data.attribution_days, locale)}`, { n: data.attribution_days })">
          <template #help><UiHelp :title="t('reports.campaigns.orders')" :text="t('reports.campaigns.ordersHelp')" :href="helpUrl('reports-campaigns', locale)" /></template>
        </UiStat>
        <UiStat :label="t('reports.campaigns.revenue')" :value="formatMoney({ amount: data.revenue_minor, currency: data.currency }, locale)" />
        <UiStat :label="t('reports.campaigns.cost')" :value="formatUsd(data.cost_micros, locale)" :hint="t('costs.estimate', { amount: formatLocalEstimate(data.local_estimate, locale) })" />
        <UiStat :label="t('reports.campaigns.perOrder')" :value="formatUsd(data.cost_per_order_micros, locale)" :hint="data.cost_per_order_micros == null ? t('reports.campaigns.noOrders') : undefined" />
      </div>

      <div class="mt-6 grid gap-6 lg:grid-cols-[1.4fr_1fr]" :class="{ 'opacity-60': status === 'pending' }">
        <UiCard :title="t('reports.campaigns.reach')">
          <UiEmptyState v-if="!data.sent" compact icon="megaphone" :title="t('reports.campaigns.notSent')" />
          <ReportBars v-else :items="reach" :max="data.sent" />
        </UiCard>
        <UiCard :title="t('reports.campaigns.other')">
          <dl class="space-y-3 text-sm">
            <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.campaigns.optedOut') }}</dt><dd class="font-semibold tabular-nums" :class="{ 'text-warning': data.opted_out > 0 }">{{ num(data.opted_out) }}</dd></div>
            <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.campaigns.failed') }}</dt><dd class="font-semibold tabular-nums" :class="{ 'text-danger': data.failed > 0 }">{{ num(data.failed) }}</dd></div>
            <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.campaigns.billable') }}</dt><dd class="font-semibold tabular-nums">{{ num(data.billable) }}</dd></div>
            <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.campaigns.free') }}</dt><dd class="font-semibold tabular-nums">{{ num(data.free) }}</dd></div>
          </dl>
        </UiCard>
      </div>
      <p class="mt-4 text-caption text-muted">{{ t('reports.campaigns.attribution') }}</p>
    </template>
  </ReportsFrame>
</template>
