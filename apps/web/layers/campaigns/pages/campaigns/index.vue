<script setup lang="ts">
import { CAMPAIGN_STATUSES, campaignTone, isCampaignStatus, type Campaign } from '../../utils/campaigns'
import type { TableColumn } from '../../../ui/components/UiTable.vue'

// Campaigns, newest first. The status filter lives in the URL (?status=).
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can } = usePermissions()
const toast = useToast()
useHead({ title: () => `${t('nav.campaigns')} · ${t('brand.name')}` })

const status = computed({
  get: () => (isCampaignStatus(route.query.status) ? route.query.status : 'all'),
  set: (s: string) => router.replace({ query: { ...route.query, status: s === 'all' ? undefined : s } }),
})
const statusChip = chipModel(status)
const chips = computed(() => [{ id: 'all', label: t('campaigns.filter.all') }, ...CAMPAIGN_STATUSES.map((s) => ({ id: s, label: t(`campaigns.status.${s}`) }))])

const rows = ref<Campaign[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const error = ref<ApiError | null>(null)
/** The API answers 404 where Campaigns is not rolled out for the workspace yet. */
const unavailable = ref(false)

async function page(cursor?: string) {
  const res = await call(useApi().GET('/campaigns', {
    params: { ...inWorkspace(), query: { per_page: 25, ...(isCampaignStatus(status.value) ? { status: status.value } : {}), ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  rows.value = []
  next.value = null
  loading.value = true
  error.value = null
  unavailable.value = false
  try {
    const r = await page()
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) unavailable.value = true
    else error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    loading.value = false
  }
}
async function loadMore() {
  if (!next.value || loading.value) return
  loading.value = true
  try {
    const r = await page(next.value)
    rows.value = [...rows.value, ...r.data.filter((c) => !rows.value.some((x) => x.id === c.id))]
    next.value = r.next
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    loading.value = false
  }
}
watch([status, () => session.workspaceId], reload, { immediate: true })

const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('campaigns.col.name'), primary: true },
  { id: 'status', label: t('campaigns.col.status') },
  { id: 'template', label: t('campaigns.col.template') },
  { id: 'audience', label: t('campaigns.col.audience'), numeric: true },
  { id: 'delivered', label: t('campaigns.col.delivered'), numeric: true },
  { id: 'read', label: t('campaigns.col.read'), numeric: true },
  { id: 'when', label: t('campaigns.col.when'), class: 'whitespace-nowrap' },
])
const num = (n?: number | null) => (n == null ? '—' : formatNumber(n, locale.value))
const share = (n: number | undefined, c: Campaign) => (c.stats && c.stats.total > 0 && n !== undefined ? formatPercent(n / c.stats.total, locale.value, 0) : '')
/** The moment that matters for the state: when it starts, started, or was last edited. */
function when(c: Campaign): { label: string; at: string } {
  if (c.status === 'scheduled' && c.schedule_at) return { label: t('campaigns.when.starts'), at: c.schedule_at }
  if (c.status === 'draft') return { label: t('campaigns.when.edited'), at: c.updated_at }
  if (c.started_at) return { label: t('campaigns.when.started'), at: c.started_at }
  return { label: t('campaigns.when.created'), at: c.failed_at ?? c.cancelled_at ?? c.created_at }
}
const rowTo = (c: Campaign) => (c.status === 'draft' && can('campaigns.campaigns.create') ? { path: '/campaigns/new', query: { id: c.id } } : `/campaigns/${c.id}`)
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="t('nav.campaigns')" :subtitle="t('campaigns.sub')" :help-href="helpUrl('campaigns', locale)">
      <template v-if="!unavailable" #actions>
        <UiButton v-if="can('contacts.consent.manage')" to="/campaigns/consent" variant="secondary" size="sm"><UiIcon name="upload" :size="16" />{{ t('consent.import.cta') }}</UiButton>
        <UiButton v-if="can('campaigns.campaigns.create')" to="/campaigns/new" size="sm"><UiIcon name="plus" :size="16" />{{ t('campaigns.new') }}</UiButton>
      </template>
      <UiFilterChips v-if="!unavailable" v-model="statusChip" :label="t('campaigns.col.status')" :chips="chips" />
    </UiPageHeader>

    <UiCard v-if="unavailable">
      <UiEmptyState icon="megaphone" :title="t('campaigns.unavailable.title')" :body="t('campaigns.unavailable.body')">
        <UiButton to="/support" variant="secondary" size="sm">{{ t('campaigns.unavailable.contact') }}</UiButton>
      </UiEmptyState>
    </UiCard>

    <UiTable
      v-else
      :caption="status === 'all' ? t('nav.campaigns') : t(`campaigns.status.${status}`)"
      :columns="columns"
      :rows="rows"
      stack
      :loading="loading && !rows.length"
      :error="!!error"
      :skeleton-rows="6"
      :row-to="rowTo"
      :row-label="(c) => c.name"
      :loaded="rows.length"
      :has-more="!!next"
      :loading-more="loading && rows.length > 0"
      @load-more="loadMore"
    >
      <template #cell-name="{ row: c }"><bdi class="font-semibold">{{ c.name }}</bdi></template>
      <template #cell-status="{ row: c }">
        <span class="inline-flex flex-wrap items-center gap-1.5 max-md:justify-end">
          <UiBadge :tone="campaignTone(c.status)">{{ t(`campaigns.status.${c.status}`) }}</UiBadge>
          <UiBadge v-if="c.status === 'scheduled' && c.deferred_for_daily_limit" tone="warning"><UiIcon name="clock" :size="13" />{{ t('campaigns.limitShort') }}</UiBadge>
          <UiBadge v-else-if="c.status === 'scheduled' && c.deferred_for_quiet_hours" tone="warning"><UiIcon name="clock" :size="13" />{{ t('campaigns.quietShort') }}</UiBadge>
          <UiBadge v-if="c.parts && c.parts.total > 1" tone="neutral">{{ t('campaigns.parts.badge', { current: formatNumber(c.parts.current, locale), total: formatNumber(c.parts.total, locale) }) }}</UiBadge>
        </span>
      </template>
      <template #cell-template="{ row: c }">
        <span class="block max-w-56 truncate" dir="ltr">{{ c.template.name }}</span>
        <span class="block text-caption text-muted">{{ t(`campaigns.category.${c.template.category}`) }}</span>
      </template>
      <template #cell-audience="{ row: c }">{{ num(c.stats?.total ?? c.audience.count) }}</template>
      <template #cell-delivered="{ row: c }">
        <template v-if="c.stats">{{ num(c.stats.reached.delivered) }} <span class="text-caption text-muted">{{ share(c.stats.reached.delivered, c) }}</span></template>
        <template v-else>—</template>
      </template>
      <template #cell-read="{ row: c }">
        <template v-if="c.stats">{{ num(c.stats.reached.read) }} <span class="text-caption text-muted">{{ share(c.stats.reached.read, c) }}</span></template>
        <template v-else>—</template>
      </template>
      <template #cell-when="{ row: c }">
        <span class="text-muted">{{ when(c).label }} <bdi>{{ formatDateTime(when(c).at, locale) }}</bdi></span>
      </template>

      <template #error>
        <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" :no-retry="error?.status === 403" support-to="/support" @retry="reload" />
      </template>
      <template #empty>
        <UiEmptyState v-if="status !== 'all'" variant="filtered" :title="t('campaigns.empty.filtered')" :body="t('campaigns.empty.filteredBody')">
          <UiButton variant="secondary" size="sm" @click="status = 'all'">{{ t('ui.filters.clear') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState
          v-else
          variant="first-run"
          icon="megaphone"
          :title="t('campaigns.empty.title')"
          :body="t('campaigns.empty.body')"
          :steps="[t('campaigns.empty.step1'), t('campaigns.empty.step2'), t('campaigns.empty.step3')]"
          :learn-more-href="helpUrl('campaigns', locale)"
          :learn-more-label="t('campaigns.empty.guide')"
        >
          <UiButton v-if="can('campaigns.campaigns.create')" to="/campaigns/new" size="sm"><UiIcon name="plus" :size="16" />{{ t('campaigns.new') }}</UiButton>
          <UiButton v-if="can('contacts.consent.manage')" to="/campaigns/consent" variant="secondary" size="sm"><UiIcon name="upload" :size="16" />{{ t('consent.import.cta') }}</UiButton>
          <UiButton v-if="can('whatsapp.templates.view')" to="/settings/whatsapp" variant="ghost" size="sm">{{ t('campaigns.empty.templates') }}</UiButton>
        </UiEmptyState>
      </template>
    </UiTable>
  </UiPage>
</template>
