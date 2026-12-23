<script setup lang="ts">
import type { DateRange } from '../../../ui/utils/daterange'
import { formatUsd } from '../../../analytics/utils/reports'
import { isCampaignStatus, listTotals, SIDE_STATUSES, type CampaignResultSummary } from '../../utils/campaigns'

/**
 * Campaigns (W30): the side panel with the states, templates, segments and consent; what Meta has charged this
 * month; the period's numbers; the list. The state filter lives in the URL (?status=). The tiles need Reports
 * (GET /analytics/campaigns) and are simply not there without it.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, mark, optIn } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const { meter } = useCostMeter()
useHead({ title: () => `${t('nav.campaigns')} · ${t('brand.name')}` })

const status = computed({
  get: () => (isCampaignStatus(route.query.status) ? route.query.status : 'all'),
  set: (s: string) => router.replace({ query: { ...route.query, status: s === 'all' ? undefined : s } }),
})
const statusChip = chipModel(status)
const chips = computed(() => [{ id: 'all', label: t('campaigns.filter.all') }, ...SIDE_STATUSES.map((s) => ({ id: s, label: t(`campaigns.side.status.${s}`) }))])
/** The API answers 404 where Campaigns is not rolled out for the workspace yet. */
const unavailable = ref(false)

// ---- the period's numbers (Reports) ---------------------------------------------------------------------------------
const reports = computed(() => enabled('reports') && can('analytics.reports.view'))
const today = computed(() => todayIn(timeZone.value))
const range = ref<DateRange | null>(null)
const period = computed<DateRange>(() => range.value ?? { from: `${today.value.slice(0, 7)}-01`, to: today.value })
const results = ref<CampaignResultSummary[] | null>(null)
const resultsFailed = ref(false)
const resultsLoading = ref(false)
let asked = 0
async function loadResults() {
  if (!reports.value || !session.workspaceId) return void (results.value = null)
  const mine = ++asked
  resultsLoading.value = true
  resultsFailed.value = false
  try {
    const data = (await call(useApi().GET('/analytics/campaigns', { params: { ...inWorkspace(), query: period.value } }))).data ?? []
    if (mine === asked) results.value = data
  } catch {
    // the tiles are an extra: the list below still works
    if (mine === asked) { results.value = null; resultsFailed.value = true }
  } finally {
    if (mine === asked) resultsLoading.value = false
  }
}
watch([reports, period, () => session.workspaceId], loadResults, { immediate: true })
const totals = computed(() => (results.value ? listTotals(results.value) : null))
const tilesLoading = computed(() => resultsLoading.value && !results.value)
const templatesTo = computed(() => (optIn('whatsapp_onboarding') ? { path: '/settings/whatsapp', query: { tab: 'templates' } } : '/settings/whatsapp'))
</script>

<template>
  <UiFrame :title="t('nav.campaigns')" :side-label="t('campaigns.side.label')">
    <template #side><CampaignsSide :status="status" current="list" /></template>
    <template #topbar>
      <UiFeatureMark v-if="mark('campaigns')" :state="mark('campaigns')!" />
      <div v-if="!unavailable" class="ms-auto flex items-center gap-2">
        <UiDateRange v-if="reports" v-model="range" :label="t('campaigns.list.period')" :today="today" :max="today" :presets="['thisMonth', 'last7', 'last30', 'lastMonth']" class="max-md:hidden" />
        <UiButton v-if="can('whatsapp.templates.view')" :to="templatesTo" variant="secondary" size="sm" class="max-md:hidden"><UiIcon name="note" :size="14" />{{ t('campaigns.side.templates') }}</UiButton>
        <UiButton v-if="can('contacts.consent.manage')" to="/campaigns/consent" variant="secondary" size="sm" class="max-desk:hidden"><UiIcon name="upload" :size="14" />{{ t('consent.import.cta') }}</UiButton>
        <UiButton v-if="can('whatsapp.templates.view')" :to="templatesTo" icon="note" :label="t('campaigns.side.templates')" variant="ghost" size="sm" class="md:hidden" />
        <UiButton v-if="can('campaigns.campaigns.create')" to="/campaigns/new" icon="plus" :label="t('campaigns.new')" size="sm" class="desk:hidden" />
      </div>
    </template>

    <div v-if="unavailable" class="px-gutter py-4">
      <UiProblemState kind="feature-off" :title="t('campaigns.unavailable.title')" :body="t('campaigns.unavailable.body')">
        <UiButton to="/support" variant="secondary" size="sm">{{ t('campaigns.unavailable.contact') }}</UiButton>
      </UiProblemState>
    </div>

    <div v-else class="flex flex-col gap-3.5 px-gutter py-4">
      <!-- who bills what: Meta, directly; with what the month has cost so far where Reports are on -->
      <p class="flex flex-wrap items-center gap-x-2.5 gap-y-1 rounded-card border border-indigo/20 bg-surface-selected px-3.5 py-2.5 text-caption text-ink">
        <UiIcon name="card" :size="16" class="shrink-0 text-indigo" />
        <span class="min-w-0 flex-1 basis-64">
          {{ t('campaigns.list.metaNote') }}
          <template v-if="meter">{{ t('campaigns.list.metaMonth') }} <strong class="font-semibold"><bdi>{{ formatUsd(meter.month.cost_micros, locale) }}</bdi></strong>.</template>
        </span>
        <a :href="helpUrl('cost-estimate', locale)" target="_blank" rel="noopener" class="font-medium text-indigo hover:underline">{{ t('campaigns.list.pricing') }}<span class="sr-only"> {{ t('ui.newTab') }}</span></a>
      </p>

      <template v-if="reports && !resultsFailed">
        <UiDateRange v-model="range" :label="t('campaigns.list.period')" :today="today" :max="today" :presets="['thisMonth', 'last7', 'last30', 'lastMonth']" class="md:hidden" />
        <div class="grid grid-cols-2 gap-3 desk:grid-cols-4">
          <UiKpi :label="t('campaigns.list.kpi.delivered')" :value="totals?.delivered ?? null" :hint="t(totals?.capped ? 'campaigns.list.kpi.capped' : 'campaigns.list.kpi.started')" :loading="tilesLoading" />
          <UiKpi :label="t('campaigns.list.kpi.readRate')" :value="totals ? (totals.readRate === null ? '—' : formatPercent(totals.readRate, locale, 0)) : null" :hint="t('campaigns.list.kpi.ofDelivered')" :loading="tilesLoading" />
          <UiKpi :label="t('campaigns.list.kpi.failed')" :value="totals?.failed ?? null" :hint="t('campaigns.list.kpi.notCharged')" :loading="tilesLoading" />
          <UiKpi :label="t('campaigns.list.kpi.cost')" :value="totals ? formatUsd(totals.costMicros, locale) : null" :hint="t('campaigns.list.kpi.costHint')" :loading="tilesLoading" :to="'/reports/campaigns'" />
        </div>
      </template>

      <!-- below 1200 px the side panel is folded: the states are one tap away here -->
      <UiFilterChips v-model="statusChip" :label="t('campaigns.col.status')" :chips="chips" class="desk:hidden" />

      <CampaignsList :status="status" @unavailable="(v) => (unavailable = v)" @clear="status = 'all'" />
    </div>
  </UiFrame>
</template>
