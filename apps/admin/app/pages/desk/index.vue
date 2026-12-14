<script setup lang="ts">
import type { components } from '~/types/api'

/** The help desk queue (D1): mine, unassigned, open, all. Newest activity first; refreshes every 30 seconds. */
type Row = components['schemas']['DeskTicket']
type View = 'mine' | 'unassigned' | 'open' | 'all'

const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.desk')} · Trik admin` })

const view = ref<View>('unassigned')
const q = ref('')
const items = ref<Row[]>([])
const counts = ref({ mine: 0, unassigned: 0, open: 0 })
const next = ref<string | null>(null)
const failed = ref(false)
/** a background refresh failed: the list on screen stays, with a quiet note (never a live region: it is a poll) */
const stale = ref(false)
const loading = ref(false)
const loadingMore = ref(false)
const searched = ref('')

let run = 0
async function load(cursor?: string, background = false) {
  const mine = ++run
  if (cursor) loadingMore.value = true
  else if (!background) loading.value = true
  const term = q.value.trim()
  try {
    const res = await adminCall(() => api.GET('/admin/desk/tickets', { params: { query: { view: view.value, per_page: 50, ...(term ? { q: term } : {}), ...(cursor ? { cursor } : {}) } } }))
    if (mine !== run) return
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta.next_cursor ?? null
    counts.value = res.meta.counts
    searched.value = term
    failed.value = false
    stale.value = false
  } catch {
    if (mine !== run) return
    if (cursor) useToast().error(t('states.error.more'))
    else if (background && items.value.length) stale.value = true
    else {
      items.value = []
      failed.value = true
    }
  } finally {
    if (mine === run) {
      loading.value = false
      loadingMore.value = false
    }
  }
}
onMounted(() => load())
watch(view, () => {
  items.value = []
  load()
})
/**
 * The 30-second refresh. With one page on screen it re-reads that page. With more pages loaded it must not drop the
 * rows the agent is reading, so it keeps them and only refreshes the tab counts (one row is asked for: the counts
 * come in `meta` whatever the page size). A failed count refresh is silent: the next one tries again.
 */
async function refreshCounts() {
  const mine = run
  const shown = view.value
  try {
    const res = await adminCall(() => api.GET('/admin/desk/tickets', { params: { query: { view: shown, per_page: 1, ...(searched.value ? { q: searched.value } : {}) } } }))
    if (mine === run && shown === view.value) counts.value = res.meta.counts
  } catch {
    // the counts on screen stay
  }
}
function refresh() {
  if (document.visibilityState !== 'visible' || loading.value || loadingMore.value) return
  if (items.value.length > 50) refreshCounts()
  else load(undefined, true)
}
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(refresh, 30_000)))
onBeforeUnmount(() => clearInterval(timer))
function clear() {
  q.value = ''
  load()
}

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const priorityTone = { urgent: 'danger', high: 'warning', normal: 'neutral', low: 'neutral' } as const
const statusTone = { new: 'indigo', open: 'info', waiting: 'warning', solved: 'success', closed: 'neutral' } as const
const tabs = computed(() => [
  { id: 'mine', label: t('desk.views.mine'), count: counts.value.mine },
  { id: 'unassigned', label: t('desk.views.unassigned'), count: counts.value.unassigned },
  { id: 'open', label: t('desk.views.open'), count: counts.value.open },
  { id: 'all', label: t('desk.views.all') },
])
const columns = computed<HqColumn[]>(() => [
  { id: 'subject', label: t('desk.subject'), primary: true },
  { id: 'seller', label: t('desk.seller') },
  { id: 'priority', label: t('desk.priority') },
  { id: 'status', label: t('desk.status') },
  { id: 'assignee', label: t('desk.assignee'), class: 'text-muted' },
  { id: 'updated_at', label: t('desk.updated'), class: 'text-muted whitespace-nowrap' },
])
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="t('nav.desk')" :subtitle="t('desk.sub')">
      <div class="w-full sm:max-w-md"><UiSearchField v-model="q" :label="t('states.desk.searchLabel')" :placeholder="t('desk.search')" @search="load()" /></div>
    </UiPageHeader>

    <UiTabs id="desk" :model-value="view" :label="t('states.desk.viewsLabel')" :tabs="tabs" class="mb-4" @update:model-value="(v) => (view = v as View)" />
    <div :id="tabPanelId('desk', view)" role="tabpanel" :aria-labelledby="tabDomId('desk', view)">
      <UiAlert v-if="stale" tone="warning" class="mb-4">
        {{ t('states.stale') }}
        <template #action><UiButton size="sm" variant="secondary" @click="load()">{{ t('ui.error.retry') }}</UiButton></template>
      </UiAlert>
      <UiTable
        :caption="t(`desk.views.${view}`)" :columns="columns" :rows="items" stack
        :loading="loading" :error="failed" :row-to="(r) => `/desk/${r.id}`"
        :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="next && load(next)"
      >
        <template #cell-subject="{ row }"><bdi>#{{ row.number }}</bdi> · <span dir="auto">{{ row.subject }}</span></template>
        <template #cell-seller="{ row }">
          <span class="block font-medium">{{ row.workspace_name ?? row.requester.name }}</span>
          <span class="block text-caption text-muted"><bdi class="break-all" dir="ltr">{{ row.requester.email }}</bdi> · {{ t(`desk.channels.${row.channel}`) }}</span>
        </template>
        <template #cell-priority="{ row }"><UiBadge :tone="priorityTone[row.priority]">{{ t(`desk.priorities.${row.priority}`) }}</UiBadge></template>
        <template #cell-status="{ row }"><UiBadge :tone="statusTone[row.status]">{{ t(`desk.statuses.${row.status}`) }}</UiBadge></template>
        <template #cell-assignee="{ row }">{{ row.assignee?.name ?? t('desk.nobody') }}</template>
        <template #cell-updated_at="{ row }">{{ ago(row.updated_at) }}</template>
        <template #empty>
          <UiEmptyState v-if="searched" variant="filtered" :title="t('states.empty.deskSearchTitle')" :body="t('states.empty.searchBody', { q: searched })">
            <UiButton variant="secondary" @click="clear">{{ t('states.empty.clearSearch') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else-if="view === 'all'" icon="inbox" :title="t('states.empty.deskAllTitle')" :body="t('states.empty.deskAllBody')" />
          <UiEmptyState v-else variant="done" :title="t(`states.empty.desk.${view}Title`)" :body="t(`states.empty.desk.${view}Body`)">
            <UiButton v-if="view !== 'open'" variant="secondary" @click="view = 'open'">{{ t('states.empty.deskSeeOpen') }}</UiButton>
          </UiEmptyState>
        </template>
        <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
      </UiTable>
    </div>
  </UiPage>
</template>
