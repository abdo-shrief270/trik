<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * The desk's queue (D1; H8): mine, unassigned, open, all, and the search. Newest activity first; it refreshes every 30
 * seconds while the page is visible. In its own component, so typing a reply doesn't redraw it.
 */
type Row = components['schemas']['DeskTicket']
type View = 'mine' | 'unassigned' | 'open' | 'all'

defineProps<{ current?: string | null }>()
const { t } = useI18n()
const route = useRoute()
const api = useAdminApi()
const { when } = useWhen()
const { set } = useHqCounts()

const VIEWS = ['mine', 'unassigned', 'open', 'all'] as const
const view = useState<View>('desk-view', () => 'open')
if ((VIEWS as readonly string[]).includes(String(route.query.view))) view.value = route.query.view as View
const q = useState('desk-q', () => '')
if (typeof route.query.q === 'string') q.value = route.query.q.slice(0, 100)
const status = ref('')
const priority = ref('')
const items = ref<Row[]>([])
const counts = ref({ mine: 0, unassigned: 0, open: 0 })
const next = ref<string | null>(null)
const failed = ref(false)
/** a background refresh failed: the list on screen stays, with a quiet note (never a live region: it is a poll) */
const stale = ref(false)
const loading = ref(false)
const loadingMore = ref(false)
const searched = ref('')
const filters = () => ({ view: view.value, ...(status.value ? { status: status.value as Row['status'] } : {}), ...(priority.value ? { priority: priority.value as Row['priority'] } : {}) })

let run = 0
async function load(cursor?: string, background = false) {
  const mine = ++run
  if (cursor) loadingMore.value = true
  else if (!background) loading.value = true
  const term = q.value.trim()
  try {
    const res = await adminCall(() => api.GET('/admin/desk/tickets', { params: { query: { ...filters(), per_page: 50, ...(term ? { q: term } : {}), ...(cursor ? { cursor } : {}) } } }))
    if (mine !== run) return
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta.next_cursor ?? null
    counts.value = res.meta.counts
    set('desk', res.meta.counts.open)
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
watch([view, status, priority], () => {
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
defineExpose({ refresh: () => load(undefined, true) })
function clear() {
  q.value = ''
  status.value = ''
  priority.value = ''
  load()
}
const chips = computed(() => VIEWS.map((v) => ({ id: v, label: t(`desk.views.${v}`), ...(v === 'all' ? {} : { count: counts.value[v] }) })))
const statuses = computed(() => (['new', 'open', 'waiting', 'solved', 'closed'] as const).map((s) => ({ value: s, label: t(`desk.statuses.${s}`) })))
const priorities = computed(() => (['urgent', 'high', 'normal', 'low'] as const).map((p) => ({ value: p, label: t(`desk.priorities.${p}`) })))
</script>

<template>
  <div class="flex min-h-0 min-w-0 flex-1 flex-col">
    <div class="flex shrink-0 flex-col gap-2.5 border-b border-line px-3.5 py-3">
      <UiSearchField v-model="q" :label="t('states.desk.searchLabel')" :placeholder="t('desk.search')" @search="load()" />
      <UiFilterChips :model-value="view" :label="t('states.desk.viewsLabel')" :chips="chips" @update:model-value="(v) => (view = v as View)" />
      <div class="flex gap-2"><HqFilter v-model="status" :label="t('desk.status')" :options="statuses" /><HqFilter v-model="priority" :label="t('desk.priority')" :options="priorities" /></div>
    </div>
    <UiAlert v-if="stale" tone="warning" class="m-3">{{ t('states.stale') }}<template #action><UiButton size="sm" variant="secondary" @click="load()">{{ t('ui.error.retry') }}</UiButton></template></UiAlert>
    <div class="relative min-h-0 flex-1 overflow-y-auto" :aria-busy="loading || undefined">
      <UiErrorState v-if="failed" compact :message="t('states.error.list')" :retrying="loading" @retry="load()" />
      <UiSkeletonRows v-else-if="loading && !items.length" shape="list" :rows="6" />
      <template v-else-if="!items.length">
        <UiEmptyState v-if="searched || status || priority" variant="filtered" :title="t('states.empty.deskSearchTitle')" :body="searched ? t('states.empty.searchBody', { q: searched }) : t('ff.noneBody')"><UiButton variant="secondary" @click="clear">{{ t('states.empty.clearSearch') }}</UiButton></UiEmptyState>
        <UiEmptyState v-else-if="view === 'all'" icon="inbox" :title="t('states.empty.deskAllTitle')" :body="t('states.empty.deskAllBody')" />
        <UiEmptyState v-else variant="done" :title="t(`states.empty.desk.${view}Title`)" :body="t(`states.empty.desk.${view}Body`)"><UiButton v-if="view !== 'open'" variant="secondary" @click="view = 'open'">{{ t('states.empty.deskSeeOpen') }}</UiButton></UiEmptyState>
      </template>
      <template v-else>
        <UiListMotion tag="ul" :keys="items.map((r) => r.id)">
          <li v-for="r in items" :key="r.id" class="border-b border-line-soft">
            <NuxtLink :to="`/desk/${r.id}`" class="relative flex gap-2.5 px-3.5 py-3 transition-colors duration-fast hover:bg-surface-hover focus-visible:-outline-offset-2" :class="current === r.id ? 'bg-surface-selected before:absolute before:inset-y-0 before:start-0 before:w-[3px] before:bg-indigo' : ''" :aria-current="current === r.id ? 'true' : undefined">
              <UiAvatar :id="r.requester.email" :name="r.requester.name" size="sm" />
              <span class="min-w-0 flex-1">
                <span class="flex items-baseline gap-2"><span class="min-w-0 flex-1 truncate" :class="r.status === 'new' ? 'font-bold' : 'font-semibold'"><bdi>{{ r.requester.name }}</bdi><template v-if="r.workspace_name"> · <bdi>{{ r.workspace_name }}</bdi></template></span><span class="shrink-0 text-caption text-muted">{{ when(r.updated_at) }}</span></span>
                <span class="block truncate text-caption text-muted"><bdi>{{ r.subject }}</bdi></span>
                <span class="mt-1 flex flex-wrap items-center gap-1.5"><UiChip tone="out"><bdi>#{{ r.number }}</bdi></UiChip><UiChip :tone="chipOf(deskStatusTone[r.status])">{{ t(`desk.statuses.${r.status}`) }}</UiChip><UiChip v-if="r.priority === 'high' || r.priority === 'urgent'" :tone="chipOf(deskPriorityTone[r.priority])">{{ t(`desk.priorities.${r.priority}`) }}</UiChip><bdi class="ms-auto text-caption text-muted">{{ r.assignee?.name ?? t('desk.nobody') }}</bdi></span>
              </span>
            </NuxtLink>
          </li>
        </UiListMotion>
        <UiPagination class="px-3.5 py-3" :loaded="items.length" :has-more="!!next && !loading" :loading="loadingMore" @load-more="next && load(next)" />
      </template>
    </div>
  </div>
</template>
