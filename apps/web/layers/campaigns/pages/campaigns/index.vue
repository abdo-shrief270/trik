<script setup lang="ts">
import { formatUsd, presetRange } from '../../../analytics/utils/reports'
import { CAMPAIGN_STATUSES, campaignTotals, isCampaignStatus, type Campaign } from '../../utils/campaigns'

// Campaigns, newest first (W30). The state is in the address (?status=); the side panel, or chips on a phone, choose it.
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const whenOf = useWhen()
const { nameOf: segmentName } = useSegments()
const { meter } = useCostMeter()
const toast = useToast()
const intro = useFeatureIntro('campaigns')
const tablet = useMediaQuery(FRAME_QUERY.tablet)
useHead({ title: () => `${t('nav.campaigns')} · ${t('brand.name')}` })

const status = computed({
  get: () => (isCampaignStatus(route.query.status) ? route.query.status : 'all'),
  set: (s: string) => router.replace({ query: { ...route.query, status: s === 'all' ? undefined : s } }),
})
const statusChip = chipModel(status)
const chips = computed(() => [{ id: 'all', label: t('campaigns.filter.all') }, ...CAMPAIGN_STATUSES.map((s) => ({ id: s, label: t(`campaigns.status.${s}`) }))])

// ---- the list -----------------------------------------------------------------------------------------------------
const rows = shallowRef<Campaign[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const error = ref<ApiError | null>(null)
let asked = 0 // only the latest request may fill the list (a quick change of state, a slow answer)

async function page(cursor?: string) {
  const res = await call(useApi().GET('/campaigns', {
    params: { ...inWorkspace(), query: { per_page: 25, ...(isCampaignStatus(status.value) ? { status: status.value } : {}), ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  const mine = ++asked
  rows.value = []
  next.value = null
  loading.value = true
  error.value = null
  try {
    const r = await page()
    if (mine !== asked) return
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    if (mine === asked) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === asked) loading.value = false
  }
}
/** The first page again under the rows that are there: another state, new counters, a new campaign. */
async function refreshQuietly() {
  if (loading.value || error.value) return
  const mine = asked
  const r = await page()
  if (mine !== asked) return
  if (r.next === null) next.value = null
  else if (rows.value.length <= r.data.length) next.value = r.next
  rows.value = firstPageOver(rows.value, r.data, r.next !== null)
}
useLive('campaigns', refreshQuietly)
async function loadMore() {
  if (!next.value || loading.value) return
  const mine = asked
  loading.value = true
  try {
    const r = await page(next.value)
    if (mine !== asked) return
    rows.value = [...rows.value, ...r.data.filter((c) => !rows.value.some((x) => x.id === c.id))]
    next.value = r.next
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    if (mine === asked) loading.value = false
  }
}
watch([status, () => session.workspaceId], reload, { immediate: true })
const { cancel, cancelRest } = useCampaignCancel((c) => (rows.value = rows.value.map((x) => (x.id === c.id ? c : x))), reload)

const rowTo = (c: Campaign) => (c.status === 'draft' && can('campaigns.campaigns.create') ? { path: '/campaigns/new', query: { id: c.id } } : `/campaigns/${c.id}`)
/** The state, with the moment that matters for it: "Sent · 18 Dec", "26 Dec, 18:00". */
function when(c: Campaign): string {
  const name = t(`campaigns.status.${c.status}`)
  if (c.status === 'scheduled' && c.schedule_at) return whenOf(c.schedule_at, true)
  if (c.status === 'completed' && c.started_at) return `${name} · ${whenOf(c.started_at)}`
  return name
}
const who = (c: Campaign) => segmentName(c.audience.segment_id) ?? (c.audience.segment_id ? t('campaigns.who.segment') : t(`campaigns.who.${c.audience.purpose}`))

// ---- the period's numbers (the campaign report, where reports are on) ---------------------------------------------
const PERIODS = ['month', '30d', '90d'] as const
const period = ref<(typeof PERIODS)[number]>('month')
const mayReport = computed(() => enabled('reports') && can('analytics.reports.view'))
const { data: totals, status: totalsStatus } = useAsyncData(
  () => `campaign-totals:${session.workspaceId}:${period.value}`,
  async () => {
    if (!session.workspaceId || !mayReport.value) return null
    return campaignTotals((await call(useApi().GET('/analytics/campaigns', { params: { ...inWorkspace(), query: { ...presetRange(period.value, timeZone.value), per_page: 1 } } }))).meta.totals)
  },
  { watch: [() => session.workspaceId, mayReport, period, timeZone], default: () => null },
)
const totalsWaiting = computed(() => totalsStatus.value === 'pending' && !totals.value)
</script>

<template>
  <UiFrame :title="t('nav.campaigns')">
    <template #side><CampaignSide :current="status" /></template>
    <template #topbar>
      <FeatureBadge feature="campaigns" />
      <div class="ms-auto flex items-center gap-2">
        <UiMenu v-if="mayReport" :label="t('campaigns.period.label')" placement="end" width="w-48">
          <template #trigger="{ toggle, attrs }"><UiFilterChip icon="calendar" :label="t(`campaigns.period.${period}`)" v-bind="attrs" @click="toggle" /></template>
          <template #default="{ close }"><UiMenuItem v-for="p in PERIODS" :key="p" :checked="p === period" @click="close(); period = p">{{ t(`campaigns.period.${p}`) }}</UiMenuItem></template>
        </UiMenu>
        <UiButton v-if="can('whatsapp.templates.view')" :to="{ path: '/settings/whatsapp', query: { tab: 'templates' } }" variant="secondary" size="sm" class="max-md:hidden"><UiIcon name="note" :size="14" />{{ t('campaigns.side.templates') }}</UiButton>
        <UiButton v-if="can('campaigns.campaigns.create')" to="/campaigns/new" icon="plus" :label="t('campaigns.new')" class="md:hidden" :disabled="session.suspended" />
      </div>
    </template>

    <div class="flex flex-col gap-4 px-gutter py-4">
      <FeatureNewTip v-if="intro.tip.value" feature="campaigns" @done="intro.gotIt()" />
      <UiAlert v-if="meter" icon="card">
        {{ t('campaigns.fees.body') }} {{ t('campaigns.fees.month') }} <strong class="font-semibold whitespace-nowrap"><bdi>{{ formatUsd(meter.month.cost_micros, locale) }}</bdi></strong>.
        <a :href="helpUrl('costs-and-budget', locale)" target="_blank" rel="noopener" class="ms-1 text-indigo hover:underline">{{ t('campaigns.fees.how') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </UiAlert>

      <div v-if="mayReport && (totals || totalsWaiting)" class="grid grid-cols-2 gap-3 desk:grid-cols-4">
        <UiKpi :label="t('campaigns.kpi.delivered')" :value="totals?.delivered ?? null" :loading="totalsWaiting" :hint="t(`campaigns.period.${period}`)" />
        <UiKpi :label="t('campaigns.kpi.read')" :value="formatPercent(totals?.readRate, locale, 0)" :loading="totalsWaiting" :hint="t('campaigns.kpi.readHint')" />
        <UiKpi :label="t('campaigns.kpi.started')" :value="totals?.campaigns ?? null" :loading="totalsWaiting" :hint="t(`campaigns.period.${period}`)" to="/reports/campaigns" />
        <UiKpi :label="t('campaigns.kpi.cost')" :value="formatUsd(totals?.costMicros, locale)" :loading="totalsWaiting" :hint="t('campaigns.kpi.costHint')" to="/reports/costs" />
      </div>

      <UiFilterChips v-if="!tablet" v-model="statusChip" :label="t('campaigns.col.status')" :chips="chips" />

      <CampaignPhoneList v-if="!tablet && rows.length" :rows="rows" :to="rowTo" :when="when" :who="who" />
      <UiPagination v-if="!tablet && rows.length" :loaded="rows.length" :has-more="!!next" :loading="loading" @load-more="loadMore" />
      <CampaignTable
        v-if="tablet || !rows.length"
        :rows="rows" :caption="status === 'all' ? t('nav.campaigns') : t(`campaigns.status.${status}`)" :loading="loading" :error="!!error" :has-more="!!next"
        :to="rowTo" :when="when" :who="who" @load-more="loadMore" @cancel="cancel" @cancel-rest="cancelRest"
      >
        <template #error>
          <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" :no-retry="error?.status === 403" support-to="/support" @retry="reload" />
        </template>
        <template #empty>
          <UiEmptyState v-if="status !== 'all'" variant="filtered" :title="t('campaigns.empty.filtered')" :body="t('campaigns.empty.filteredBody')">
            <UiButton variant="secondary" size="sm" @click="status = 'all'">{{ t('ui.filters.clear') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState
            v-else variant="first-run" :title="t('campaigns.empty.title')" :body="t('campaigns.empty.body')"
            :steps="[t('campaigns.empty.step1'), t('campaigns.empty.step2'), t('campaigns.empty.step3')]" :learn-more-href="helpUrl('campaigns', locale)" :learn-more-label="t('campaigns.empty.guide')"
          >
            <UiButton v-if="can('campaigns.campaigns.create')" to="/campaigns/new" size="sm" :disabled="session.suspended"><UiIcon name="plus" :size="16" />{{ t('campaigns.new') }}</UiButton>
            <UiButton v-if="can('contacts.consent.manage')" to="/campaigns/consent" variant="secondary" size="sm"><UiIcon name="upload" :size="16" />{{ t('consent.import.cta') }}</UiButton>
            <UiButton v-if="can('whatsapp.templates.view')" to="/settings/whatsapp" variant="ghost" size="sm">{{ t('campaigns.empty.templates') }}</UiButton>
          </UiEmptyState>
        </template>
      </CampaignTable>
      <FeatureNote feature="campaigns" />
    </div>
  </UiFrame>
</template>
