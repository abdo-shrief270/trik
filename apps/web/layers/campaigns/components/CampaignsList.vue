<script setup lang="ts">
import { campaignChip, isCampaignStatus, type Campaign, type CampaignStatus } from '../utils/campaigns'
import type { TableColumn } from '../../ui/components/UiTable.vue'

/**
 * The campaigns of one state (or all), newest first, 25 at a time (W30). A table from `md`; on a phone the cards of
 * the phone drawing. It owns its rows, so the page around it (the period, the tiles) never redraws them.
 * `unavailable` tells the page the API answered 404: Campaigns is not on for this workspace.
 */
const props = defineProps<{ status: CampaignStatus | 'all' }>()
const emit = defineEmits<{ unavailable: [boolean]; clear: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()
const toast = useToast()
const wide = useBreakpoint('md')
const { segmentName } = useCampaignsSide()

const rows = ref<Campaign[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const error = ref<ApiError | null>(null)
const waiting = useDelayedLoading(() => loading.value && !rows.value.length, 300)

async function page(cursor?: string) {
  const res = await call(useApi().GET('/campaigns', {
    params: { ...inWorkspace(), query: { per_page: 25, ...(isCampaignStatus(props.status) ? { status: props.status } : {}), ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
let asked = 0
async function reload() {
  const mine = ++asked
  rows.value = []
  next.value = null
  loading.value = true
  error.value = null
  emit('unavailable', false)
  try {
    const r = await page()
    if (mine !== asked) return
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    if (mine !== asked) return
    if (e instanceof ApiError && e.status === 404) emit('unavailable', true)
    else error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === asked) loading.value = false
  }
}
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
watch([() => props.status, () => session.workspaceId], reload, { immediate: true })

const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('campaigns.col.name'), primary: true },
  { id: 'template', label: t('campaigns.col.template') },
  { id: 'audience', label: t('campaigns.col.audience'), numeric: true },
  { id: 'status', label: t('campaigns.col.status') },
  { id: 'delivered', label: t('campaigns.col.delivered'), numeric: true },
  { id: 'read', label: t('campaigns.col.read'), numeric: true },
  { id: 'when', label: t('campaigns.col.when'), class: 'whitespace-nowrap' },
  { id: 'actions', label: t('campaigns.list.actions'), hideLabel: true, align: 'end' },
])
const num = (n?: number | null) => (n == null ? '—' : formatNumber(n, locale.value))
const share = (n: number | undefined, c: Campaign) => (c.stats && c.stats.total > 0 && n !== undefined ? formatPercent(n / c.stats.total, locale.value, 0) : '')
/** Who it goes to, in a line: the segment's name where one narrows it, else the rule of the template's kind. */
const who = (c: Campaign) => segmentName(c.audience.segment_id) ?? t(`campaigns.list.everyone.${c.audience.purpose}`)
/** The moment that matters for the state: when it starts, started, or was last edited. */
function when(c: Campaign): { label: string; at: string } {
  if (c.status === 'scheduled' && c.schedule_at) return { label: t('campaigns.when.starts'), at: c.schedule_at }
  if (c.status === 'draft') return { label: t('campaigns.when.edited'), at: c.updated_at }
  if (c.started_at) return { label: t('campaigns.when.started'), at: c.started_at }
  return { label: t('campaigns.when.created'), at: c.failed_at ?? c.cancelled_at ?? c.created_at }
}
const isDraft = (c: Campaign) => c.status === 'draft' && can('campaigns.campaigns.create')
const rowTo = (c: Campaign) => (isDraft(c) ? { path: '/campaigns/new', query: { id: c.id } } : `/campaigns/${c.id}`)
const hasResults = (c: Campaign) => c.status !== 'draft' && enabled('reports') && can('analytics.reports.view')
</script>

<template>
  <div>
    <UiErrorState v-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" :no-retry="error.status === 403" support-to="/support" @retry="reload" />
    <UiSkeletonRows v-else-if="loading && !rows.length" :class="waiting ? '' : 'invisible'" :shape="wide ? 'table' : 'list'" :rows="6" :columns="6" />

    <template v-else-if="!rows.length">
      <UiEmptyState v-if="status !== 'all'" variant="filtered" :title="t('campaigns.empty.filtered')" :body="t('campaigns.empty.filteredBody')">
        <UiButton variant="secondary" size="sm" @click="emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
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

    <!-- from md: the table -->
    <UiTable
      v-else-if="wide"
      class="ui-fade-in"
      :caption="status === 'all' ? t('nav.campaigns') : t(`campaigns.status.${status}`)"
      :columns="columns"
      :rows="rows"
      :row-to="rowTo"
      :row-label="(c) => c.name"
      :loaded="rows.length"
      :has-more="!!next"
      :loading-more="loading && rows.length > 0"
      @load-more="loadMore"
    >
      <template #cell-name="{ row: c }">
        <bdi class="block max-w-72 truncate font-semibold">{{ c.name }}</bdi>
        <span class="block max-w-72 truncate text-caption font-normal text-muted">{{ who(c) }}</span>
      </template>
      <template #cell-template="{ row: c }">
        <UiChip :tone="c.template.category === 'marketing' ? 'mute' : 'info'">{{ t(`campaigns.category.${c.template.category}`) }}</UiChip>
        <span class="mt-0.5 block max-w-44 truncate text-caption text-muted" dir="ltr">{{ c.template.name }}</span>
      </template>
      <template #cell-audience="{ row: c }">{{ num(c.stats?.total ?? c.audience.count) }}</template>
      <template #cell-status="{ row: c }">
        <span class="inline-flex flex-wrap items-center gap-1.5">
          <UiChip :tone="campaignChip(c.status)">{{ t(`campaigns.status.${c.status}`) }}</UiChip>
          <UiChip v-if="c.status === 'scheduled' && c.deferred_for_daily_limit" tone="warn" icon="clock">{{ t('campaigns.limitShort') }}</UiChip>
          <UiChip v-else-if="c.status === 'scheduled' && c.deferred_for_quiet_hours" tone="warn" icon="clock">{{ t('campaigns.quietShort') }}</UiChip>
          <UiChip v-if="c.parts && c.parts.total > 1" tone="mute">{{ t('campaigns.parts.badge', { current: formatNumber(c.parts.current, locale), total: formatNumber(c.parts.total, locale) }) }}</UiChip>
        </span>
      </template>
      <template #cell-delivered="{ row: c }">{{ c.stats ? num(c.stats.reached.delivered) : '—' }}</template>
      <template #cell-read="{ row: c }">{{ c.stats ? share(c.stats.reached.read, c) || num(c.stats.reached.read) : '—' }}</template>
      <template #cell-when="{ row: c }">
        <span class="text-caption text-muted">{{ when(c).label }} <bdi>{{ formatDateTime(when(c).at, locale) }}</bdi></span>
      </template>
      <template #cell-actions="{ row: c }">
        <UiMenu :label="t('campaigns.list.actionsFor', { name: c.name })" placement="end" width="w-56">
          <template #trigger="{ toggle, attrs }"><UiButton icon="dots" :label="t('campaigns.list.actionsFor', { name: c.name })" variant="ghost" size="sm" v-bind="attrs" @click="toggle" /></template>
          <UiMenuItem v-if="isDraft(c)" icon="edit" :to="{ path: '/campaigns/new', query: { id: c.id } }">{{ t('campaigns.detail.continue') }}</UiMenuItem>
          <UiMenuItem icon="eye" :to="`/campaigns/${c.id}`">{{ t('campaigns.list.open') }}</UiMenuItem>
          <UiMenuItem v-if="hasResults(c)" icon="results" :to="`/reports/campaigns/${c.id}`">{{ t('campaigns.detail.results') }}</UiMenuItem>
        </UiMenu>
      </template>
    </UiTable>

    <!-- phone: one card a campaign -->
    <template v-else>
      <UiListMotion tag="ul" :keys="rows.map((c) => c.id)" class="ui-fade-in -mx-gutter border-t border-line" :aria-label="status === 'all' ? t('nav.campaigns') : t(`campaigns.status.${status}`)">
        <li v-for="c in rows" :key="c.id" class="border-b border-line">
          <NuxtLink :to="rowTo(c)" class="block px-gutter py-3 hover:bg-surface-hover">
            <span class="flex items-start justify-between gap-3">
              <bdi class="min-w-0 break-words font-semibold">{{ c.name }}</bdi>
              <UiChip :tone="campaignChip(c.status)" class="shrink-0">{{ t(`campaigns.status.${c.status}`) }}</UiChip>
            </span>
            <span class="mt-0.5 block text-caption text-muted">{{ who(c) }} · {{ num(c.stats?.total ?? c.audience.count) }} · {{ t(`campaigns.category.${c.template.category}`) }}</span>
            <span v-if="c.stats" class="mt-1.5 flex flex-wrap gap-x-4 gap-y-0.5 text-caption text-muted">
              <span>{{ t('campaigns.col.delivered') }} <strong class="font-semibold text-ink tabular-nums">{{ num(c.stats.reached.delivered) }}</strong></span>
              <span>{{ t('campaigns.col.read') }} <strong class="font-semibold text-ink tabular-nums">{{ share(c.stats.reached.read, c) || num(c.stats.reached.read) }}</strong></span>
              <span v-if="c.stats.failed">{{ t('campaigns.stat.failed') }} <strong class="font-semibold text-danger tabular-nums">{{ num(c.stats.failed) }}</strong></span>
            </span>
            <span class="mt-1.5 flex flex-wrap items-center gap-1.5 text-caption text-muted">
              <span>{{ when(c).label }} <bdi>{{ formatDateTime(when(c).at, locale) }}</bdi></span>
              <UiChip v-if="c.status === 'scheduled' && c.deferred_for_daily_limit" tone="warn" icon="clock">{{ t('campaigns.limitShort') }}</UiChip>
              <UiChip v-else-if="c.status === 'scheduled' && c.deferred_for_quiet_hours" tone="warn" icon="clock">{{ t('campaigns.quietShort') }}</UiChip>
              <UiChip v-if="c.parts && c.parts.total > 1" tone="mute">{{ t('campaigns.parts.badge', { current: formatNumber(c.parts.current, locale), total: formatNumber(c.parts.total, locale) }) }}</UiChip>
            </span>
          </NuxtLink>
        </li>
      </UiListMotion>
      <UiPagination class="mt-3" :loaded="rows.length" :has-more="!!next" :loading="loading && rows.length > 0" @load-more="loadMore" />
    </template>
  </div>
</template>
