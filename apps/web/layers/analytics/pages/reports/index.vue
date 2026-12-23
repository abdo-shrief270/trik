<script setup lang="ts">
import type { components } from '~/types/api'
import { barWidth, durationUnit, formatUsd, shareOf } from '../../utils/reports'

/**
 * The owner's dashboard (#140): how the business is doing today, this week and this month, and what WhatsApp costs.
 * A few numbers that matter, each one a link to the report behind it. Cash-on-delivery orders, by their status now.
 */
type Dashboard = components['schemas']['AnalyticsDashboard']
type Period = components['schemas']['DashboardPeriod']

const { t, locale } = useI18n()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { enabled } = useFeatures()

// Someone who only sees their own numbers has one report: take them to it.
watchEffect(() => {
  if (permsLoaded.value && !can('analytics.reports.view') && can('analytics.performance.view')) void navigateTo('/reports/agents', { replace: true })
})

const period = useState<Period['key']>('report-dashboard-period', () => 'today')
const source = ref('')
const { data, status, error, refresh } = useAsyncData(
  () => `report-dashboard:${session.workspaceId}`,
  async (): Promise<Dashboard> => (await call(useApi().GET('/analytics/dashboard', { params: { ...inWorkspace(), query: source.value ? { source: source.value } : {} } }))).data,
  { watch: [() => session.workspaceId, source] },
)
// The stores orders come from, for the filter (only shown when there is more than one).
const { data: sources } = useAsyncData(
  () => `report-sources:${session.workspaceId}`,
  async () => {
    try {
      const groups = (await call(useApi().GET('/analytics/funnel', { params: { ...inWorkspace(), query: { by: 'source' } } }))).data.groups
      return groups.map((g) => g.key).filter((k): k is string => !!k)
    } catch {
      return []
    }
  },
  { watch: [() => session.workspaceId], default: () => [] as string[] },
)
const sourceOptions = computed(() => [{ value: '', label: t('reports.allSources') }, ...sources.value.map((s) => ({ value: s, label: t(`reports.sources.${s}`, s) }))])

const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const cur = computed(() => data.value?.periods.find((p) => p.key === period.value) ?? null)
const num = (n?: number | null) => formatNumber(n, locale.value)
const pct = (v?: number | null) => (v == null ? '–' : formatPercent(v, locale.value))
const money = (minor: number, currency: string) => formatMoney({ amount: minor, currency }, locale.value)
const time = (seconds?: number | null) => {
  const d = durationUnit(seconds)
  return d ? t(`reports.duration.${d.unit}`, { n: formatNumber(d.n, locale.value, { maximumFractionDigits: 1 }) }) : '–'
}
const decided = computed(() => (cur.value ? cur.value.orders.confirmed + cur.value.orders.cancelled : 0))
const atDoor = computed(() => (cur.value ? cur.value.orders.delivered + cur.value.orders.refused : 0))
const quiet = computed(() => !!data.value && data.value.periods.every((p) => !p.orders.placed && !p.conversations.started && !p.message_costs.messages))
const delivered = computed(() => shareOf(cur.value?.revenue.delivered_minor ?? 0, cur.value?.revenue.confirmed_minor ?? 0))
const periods = computed(() => (['today', '7d', '30d'] as const).map((k) => ({ value: k as string, label: t(`reports.period.${k}`) })))
const inboxOn = computed(() => enabled('inbox'))
const NuxtLink = resolveComponent('NuxtLink') // not in the template: the build leaves the name there as text (a dead link)
</script>

<template>
  <ReportsFrame report="dashboard" :ranged="false" :export-extra="{ source: source || undefined }">
    <template #filters>
      <div class="max-sm:w-full sm:w-[22rem] sm:shrink-0"><UiSegmented v-model="period" block :label="t('reports.periodLabel')" :options="periods" /></div>
      <UiSelect v-if="sources.length > 1" v-model="source" class="max-sm:w-full sm:w-52" :label="t('reports.source')" hide-label :options="sourceOptions" />
    </template>

    <!-- Loading: the four headline tiles, then the three cards -->
    <div v-if="status === 'pending' && !data" aria-busy="true">
      <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
        <UiStat :label="t('reports.dash.orders')" loading /><UiStat :label="t('reports.dash.confirmation')" loading /><UiStat :label="t('reports.dash.refusal')" loading /><UiStat :label="t('reports.dash.cost')" loading />
      </div>
      <div class="mt-6 grid gap-6 lg:grid-cols-3"><UiSkeleton v-for="n in 3" :key="n" class="h-56 w-full !rounded-card" /></div>
    </div>
    <UiErrorState
      v-else-if="status === 'error'"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <template v-else-if="data && cur">
      <UiCard v-if="quiet" class="mb-6">
        <UiEmptyState variant="first-run" icon="results" :title="t('reports.dash.empty.title')" :body="t('reports.dash.empty.body')" :learn-more-href="helpUrl('reports', locale)" :learn-more-label="t('reports.guide')" />
      </UiCard>

      <!-- the headline: four numbers, each a way into its report -->
      <section class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4" :class="{ 'opacity-60': status === 'pending' }" :aria-label="t(`reports.period.${period}`)">
        <UiStat :label="t('reports.dash.orders')" :value="num(cur.orders.placed)" :hint="t('reports.dash.ordersHint', { n: num(cur.orders.open) })" to="/reports/funnel" />
        <UiStat :label="t('reports.dash.confirmation')" :value="pct(cur.confirmation_rate)" :hint="decided ? t('reports.dash.confirmationHint', { c: num(cur.orders.confirmed), n: num(decided) }) : t('reports.dash.nothingYet')" :to="enabled('orders') ? '/reports/confirmation' : '/reports/funnel'" />
        <UiStat :label="t('reports.dash.refusal')" :value="pct(cur.refusal_rate)" :hint="atDoor ? t('reports.dash.refusalHint', { r: num(cur.orders.refused), n: num(atDoor) }) : t('reports.dash.nothingYet')" to="/results" />
        <UiStat :label="t('reports.dash.cost')" :value="formatUsd(cur.message_costs.cost_micros, locale)" :hint="t('reports.dash.costHint', { n: num(cur.message_costs.messages), free: num(cur.message_costs.free) })" to="/reports/costs" />
      </section>

      <div class="mt-6 grid gap-6 lg:grid-cols-3" :class="{ 'opacity-60': status === 'pending' }">
        <!-- money: what was confirmed, and how much of it has been collected at the door -->
        <UiCard :title="t('reports.dash.revenue')">
          <template #help><UiHelp :title="t('reports.dash.revenue')" :text="t('reports.dash.revenueHelp')" :href="helpUrl('reports', locale)" /></template>
          <dl class="space-y-4 text-sm">
            <div>
              <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.dash.revConfirmed') }}</dt><dd class="text-title font-bold tabular-nums"><bdi>{{ money(cur.revenue.confirmed_minor, cur.revenue.currency) }}</bdi></dd></div>
              <div class="mt-1.5 h-2 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-2 rounded-chip bg-indigo" :style="{ width: `${cur.revenue.confirmed_minor > 0 ? 100 : 0}%` }" /></div>
            </div>
            <div>
              <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.dash.revDelivered') }}</dt><dd class="text-title font-bold tabular-nums"><bdi>{{ money(cur.revenue.delivered_minor, cur.revenue.currency) }}</bdi></dd></div>
              <div class="mt-1.5 h-2 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-2 rounded-chip bg-success" :style="{ width: `${barWidth(cur.revenue.delivered_minor, cur.revenue.confirmed_minor)}%` }" /></div>
            </div>
          </dl>
          <p class="mt-4 text-caption text-muted">{{ delivered === null ? t('reports.dash.revNone') : t('reports.dash.revShare', { p: pct(delivered) }) }}</p>
          <template #footer><NuxtLink to="/reports/funnel" class="text-sm font-semibold text-indigo hover:underline">{{ t('reports.dash.toFunnel') }}</NuxtLink></template>
        </UiCard>

        <!-- customers waiting: now, and how fast they were answered in the period -->
        <UiCard :title="t('reports.dash.conversations')">
          <dl class="space-y-3 text-sm">
            <div class="flex items-baseline justify-between gap-3">
              <dt class="text-muted">{{ t('reports.dash.firstResponse') }}</dt>
              <dd class="text-title font-bold tabular-nums"><bdi>{{ time(cur.conversations.first_response_avg_seconds) }}</bdi></dd>
            </div>
            <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.dash.started') }}</dt><dd class="font-semibold tabular-nums">{{ num(cur.conversations.started) }}</dd></div>
            <div class="flex items-baseline justify-between gap-3"><dt class="text-muted">{{ t('reports.dash.missed') }}</dt><dd class="font-semibold tabular-nums" :class="{ 'text-warning': cur.conversations.targets_missed > 0 }">{{ num(cur.conversations.targets_missed) }}</dd></div>
          </dl>
          <p class="mt-4 border-t border-line pt-4 text-caption font-semibold text-muted">{{ t('reports.dash.now') }}</p>
          <ul class="mt-2 grid grid-cols-2 gap-3 text-sm">
            <li>
              <component :is="inboxOn ? NuxtLink : 'div'" :to="inboxOn ? '/inbox' : undefined" class="block rounded-control bg-surface-sunken px-3 py-2.5" :class="{ 'hover:bg-indigo-soft': inboxOn }">
                <span class="block text-title font-bold tabular-nums">{{ num(data.now.unread_conversations) }}</span><span class="text-muted">{{ t('reports.dash.unread') }}</span>
              </component>
            </li>
            <li>
              <component :is="inboxOn ? NuxtLink : 'div'" :to="inboxOn ? { path: '/inbox', query: { od: '1' } } : undefined" class="block rounded-control px-3 py-2.5" :class="[data.now.overdue_conversations > 0 ? 'bg-warning-bg' : 'bg-surface-sunken', { 'hover:bg-indigo-soft': inboxOn && !data.now.overdue_conversations }]">
                <span class="block text-title font-bold tabular-nums" :class="{ 'text-warning': data.now.overdue_conversations > 0 }">{{ num(data.now.overdue_conversations) }}</span><span class="text-muted">{{ t('reports.dash.overdue') }}</span>
              </component>
            </li>
          </ul>
          <template #footer><NuxtLink to="/reports/agents" class="text-sm font-semibold text-indigo hover:underline">{{ t('reports.dash.toAgents') }}</NuxtLink></template>
        </UiCard>

        <CostMeter />
      </div>

      <!-- the older reports live here too -->
      <section class="mt-8" aria-labelledby="more-reports">
        <h2 id="more-reports" class="text-sm font-semibold text-muted">{{ t('reports.dash.more') }}</h2>
        <ul class="mt-3 grid gap-3 sm:grid-cols-2">
          <li>
            <NuxtLink to="/results" class="flex items-center gap-3 rounded-card border border-line bg-surface p-4 transition-shadow duration-fast hover:shadow-1">
              <UiIcon name="results" :size="20" class="shrink-0 text-indigo" />
              <span class="min-w-0 flex-1"><span class="block font-semibold">{{ t('results.title') }}</span><span class="block text-sm text-muted">{{ t('reports.dash.resultsSub') }}</span></span>
              <UiIcon name="chevronRight" :size="18" class="shrink-0 text-muted" />
            </NuxtLink>
          </li>
          <li v-if="enabled('orders')">
            <NuxtLink to="/reports/confirmation" class="flex items-center gap-3 rounded-card border border-line bg-surface p-4 transition-shadow duration-fast hover:shadow-1">
              <UiIcon name="checkCircle" :size="20" class="shrink-0 text-indigo" />
              <span class="min-w-0 flex-1"><span class="block font-semibold">{{ t('confirmationReport.title') }}</span><span class="block text-sm text-muted">{{ t('reports.dash.confirmationSub') }}</span></span>
              <UiIcon name="chevronRight" :size="18" class="shrink-0 text-muted" />
            </NuxtLink>
          </li>
        </ul>
      </section>

      <p class="mt-6 text-caption text-muted">{{ t('reports.dash.note', { zone: data.timezone, at: formatDateTime(data.generated_at, locale, data.timezone) }) }}</p>
    </template>
  </ReportsFrame>
</template>
