<script setup lang="ts">
import type { components } from '~/types/api'

/** Workspaces (H2): find one, see its plan, state and why it needs a look; its account beside the list. Never a message or a customer. */
type Row = components['schemas']['AdminWorkspaceRow']
type Detail = components['schemas']['AdminWorkspace']

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useAdminSession()
const { ago, num, day, count } = useWhen()
const w = useFeatureWords()
useHead({ title: () => `${t('nav.workspaces')} · Trik HQ` })

const STATES = ['trial', 'trial_ended', 'active', 'past_due', 'cancelled', 'expired', 'no_plan', 'suspended', 'lab'] as const
const q = ref('')
const wide = useMediaQuery(FRAME_QUERY.tablet)
const asked = (v: unknown) => (typeof v === 'string' ? v.slice(0, 40) : '')
// the filters live in the address; what is searched for (a member's email, a number) never does
const fromAddress = (query: typeof route.query) => ({ plan: asked(query.plan), state: STATES.find((s) => s === query.state && s !== 'lab') ?? '', look: query.look === '1', lab: query.lab === '1' })
const filters = reactive(fromAddress(route.query))
// a link to this page while it is open (the menu) changes the address: the list follows it
watch(() => route.query, (query) => { if (route.path === '/workspaces') Object.assign(filters, fromAddress(query)) })
const searched = ref('')
const { items, next, loading, loadingMore, failed, load, more, refresh } = useCursorList<Row>(async (cursor) => {
  const term = q.value.trim()
  const res = await adminCall(() => useAdminApi().GET('/admin/workspaces', {
    params: { query: { per_page: 50, ...(term ? { q: term } : {}), ...(filters.lab ? { include_lab: true } : {}), ...(filters.plan ? { plan: filters.plan } : {}), ...(filters.state ? { state: filters.state as Row['state'] } : {}), ...(filters.look ? { needs_look: true } : {}), ...(cursor ? { cursor } : {}) } },
  }))
  searched.value = term
  return res
})
onMounted(() => { load(); w.loadPlans() })
useLive(['workspaces', 'billing', 'channels'], refresh, { gap: 10_000, when: () => q.value.trim() === searched.value })
watch(filters, () => {
  void router.replace({ query: { ...route.query, plan: filters.plan || undefined, state: filters.state || undefined, look: filters.look ? '1' : undefined, lab: filters.lab ? '1' : undefined } })
  load()
})
const { counts } = useHqCounts()
/** The ready views (one at a time): two of them are a state, so another state chosen in the filters leaves them. In "Needs a look" those two are a filter like the other states: the ones on trial that need a look. */
const VIEWS = { all: '', look: '', trial: 'trial', due: 'past_due' } as const
type View = keyof typeof VIEWS
const isView = (state: string) => state === 'trial' || state === 'past_due'
const viewState = computed(() => !filters.look && isView(filters.state))
const view = computed({
  get: (): string => (filters.look ? 'look' : filters.state === 'trial' ? 'trial' : filters.state === 'past_due' ? 'due' : 'all'),
  set: (v: string | undefined) => Object.assign(filters, { look: v === 'look', state: VIEWS[v as View] || (isView(filters.state) ? '' : filters.state) }),
})
const tabs = computed(() => [{ id: 'all', label: t('ff.all') }, { id: 'look', label: t('workspaces.needsLook') }, { id: 'trial', label: t('workspaces.onTrial') }, { id: 'due', label: t('workspaces.states.past_due') }])
const fields = computed<FilterField[]>(() => [
  { id: 'plan', title: t('billing.plan'), many: false, options: [...w.plans.value.filter((p) => p.key !== 'trial').map((p) => ({ value: p.key, label: w.plan(p.key) })), { value: 'none', label: t('workspaces.noPlan') }] },
  { id: 'state', title: t('workspaces.state'), many: false, options: STATES.filter((s) => s !== 'lab' && (filters.look || !isView(s))).map((s) => ({ value: s, label: t(`workspaces.states.${s}`) })) },
  { id: 'lab', title: t('workspaces.also'), many: true, options: [{ value: 'lab', label: t('workspaces.includeLab') }] },
])
const chosen = computed<Chosen>(() => ({ plan: filters.plan ? [filters.plan] : [], state: filters.state && !viewState.value ? [filters.state] : [], lab: filters.lab ? ['lab'] : [] }))
const applied = computed(() => appliedFilters(fields.value, chosen.value))
const quick = computed(() => shortcuts(fields.value, chosen.value, [['plan', 'growth'], ['state', 'trial_ended'], ['lab', 'lab']]))
function press(id: string, value: string) {
  if (id === 'lab') filters.lab = !filters.lab
  else if (id === 'plan' || id === 'state') Object.assign(filters, { [id]: filters[id] === value ? '' : value })
}
const pressId = (id: string) => (id === 'q' ? clearSearch() : press(filterOf(id).field, filterOf(id).value))
const clear = () => Object.assign(filters, { plan: '', state: viewState.value ? filters.state : '', lab: false })
function clearSearch() {
  q.value = ''
  load()
}
const sheet = ref(false)
/** What an empty list names: the filters, and the search. */
const narrowing = computed(() => [...applied.value, ...(searched.value ? [{ id: 'q', label: `"${searched.value}"` }] : [])])
function clearAll() {
  q.value = ''
  view.value = 'all'
  clear()
  load()
}
const stateTone = (s: Row['state']) => (({ active: 'ok', trial: 'info', past_due: 'warn', suspended: 'bad', lab: 'warn' } as const)[s as 'active'] ?? 'mute')
const daysLeft = (iso?: string | null) => (iso ? Math.max(0, Math.ceil((Date.parse(iso) - Date.now()) / 86_400_000)) : null)
const stateWord = (r: Row) => (r.state === 'trial' && daysLeft(r.trial_ends_at) !== null ? t('workspaces.trialLeft', { n: num(daysLeft(r.trial_ends_at)) }, daysLeft(r.trial_ends_at)!) : t(`workspaces.states.${r.state}`))
const reasons = (r: Row) => r.needs_look.map((x) => t(`workspaces.look.${x}`)).join(t('states.listSep'))
const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('workspaces.nameOwner'), primary: true },
  { id: 'plan', label: t('billing.plan') },
  { id: 'state', label: t('workspaces.state') },
  { id: 'connected', label: t('workspaces.numbersStoresCol'), class: 'text-muted' },
  { id: 'orders_30d', label: t('workspaces.orders30'), numeric: true },
  { id: 'activity', label: t('workspaces.lastActivity'), class: 'text-muted' },
])

// the account beside the list: the row first, its details when they arrive
const picked = ref<Row | null>(null)
const detail = ref<Detail | null>(null)
const detailFailed = ref(false)
const panel = ref(false)
const asking = ref(false)
async function pick(r: Row) {
  picked.value = r
  panel.value = true
  detail.value = null
  detailFailed.value = false
  try {
    const res = (await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}', { params: { path: { workspace: r.id } } }))).data
    if (picked.value?.id === r.id) detail.value = res
  } catch {
    if (picked.value?.id === r.id) detailFailed.value = true
  }
}
const no2fa = computed(() => detail.value?.members.filter((m) => !m.two_factor).length ?? 0)
</script>

<template>
  <UiFrame v-model:aside-open="panel" :title="t('nav.workspaces')" :aside-label="t('workspaces.name')">
    <template #topbar><HqSub><template v-if="counts.workspaces">{{ t('workspaces.count', { n: num(counts.workspaces) }, counts.workspaces) }} · </template>{{ t('workspaces.sub') }}</HqSub></template>
    <UiTabs id="workspaces-view" v-model="view" class="px-gutter" :label="t('workspaces.views')" :tabs="tabs" />
    <div class="flex shrink-0 flex-col gap-2.5 border-b border-line px-gutter py-3">
      <UiSearchField v-model="q" class="w-full md:w-96" :label="t('workspaces.search')" :placeholder="t('workspaces.searchHint')" @search="load()" />
      <UiFilterBar button :wrap="wide" :applied="applied" :shortcuts="quick" @open="sheet = true" @remove="pressId" @press="pressId" @clear="clear" />
    </div>
    <UiFilterSheet v-model="sheet" :fields="fields" :chosen="chosen" :done="t('workspaces.show')" @press="press" @clear="clear" />

    <div :id="tabPanelId('workspaces-view', view)" class="min-w-0" role="tabpanel" :aria-labelledby="tabDomId('workspaces-view', view)">
      <HqTable
        :caption="t('nav.workspaces')" :columns="columns" :rows="items" :stack-below="680" clickable :current="picked?.id" class="md:rounded-none md:border-x-0 md:border-t-0"
        :loading="loading" :error="failed" :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="more" @row-click="pick"
      >
        <template #phone="{ row }"><HqRow press :title="row.name" :end="ago(row.last_active_at)" :lines="[[row.owner_name ?? row.owner_email, row.plan && w.plan(row.plan)], [`${count('numbers', row.numbers_active)} · ${count('stores', row.stores_active)}`, `${t('workspaces.orders30')}: ${num(row.orders_30d)}`]]" @press="pick(row)"><template #lead><UiAvatar :id="row.id" :name="row.name" square size="sm" /></template><UiChip :tone="stateTone(row.state)">{{ stateWord(row) }}</UiChip><UiChip v-for="r in row.needs_look" :key="r" :tone="r === 'number_quality_low' || r === 'past_due' ? 'warn' : 'mute'">{{ t(`workspaces.look.${r}`) }}</UiChip></HqRow></template>
        <template #cell-name="{ row }">
          <span class="inline-flex max-w-full items-center gap-2.5"><UiAvatar :id="row.id" :name="row.name" square size="sm" />
            <span class="min-w-0"><NuxtLink :to="`/workspaces/${row.id}`" class="relative font-semibold text-indigo hit-44 hover:underline"><bdi>{{ row.name }}</bdi></NuxtLink><span class="block truncate text-caption font-normal text-muted"><bdi>{{ row.owner_name ?? row.owner_email ?? '–' }}</bdi></span></span></span>
        </template>
        <template #cell-plan="{ row }">{{ row.plan ? w.plan(row.plan) : '–' }}</template>
        <template #cell-state="{ row }"><UiChip :tone="stateTone(row.state)">{{ stateWord(row) }}</UiChip><span v-if="row.needs_look.length" class="mt-0.5 block text-caption text-warning">{{ reasons(row) }}</span></template>
        <template #cell-connected="{ row }"><bdi>{{ num(row.numbers_active) }} · {{ num(row.stores_active) }}</bdi></template>
        <template #cell-orders_30d="{ row }">{{ num(row.orders_30d) }}</template>
        <template #cell-activity="{ row }">{{ ago(row.last_active_at) }}</template>
        <template #empty>
          <UiFilterNone v-if="narrowing.length" :title="t('workspaces.none')" :applied="narrowing" @remove="pressId" @clear="clearAll" />
          <UiEmptyState v-else-if="view !== 'all'" :title="t('workspaces.noneInView')"><UiButton variant="secondary" size="sm" @click="view = 'all'">{{ t('workspaces.showAll') }}</UiButton></UiEmptyState>
          <UiEmptyState v-else icon="store" :title="t('states.empty.workspacesTitle')" :body="t('states.empty.workspacesBody')" />
        </template>
        <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
      </HqTable>
    </div>

    <template v-if="picked" #aside>
      <UiEndPanel :title="picked.name" :subtitle="t('workspace.joined', { when: day(picked.created_at) })" @close="picked = null">
        <template #avatar><UiAvatar :id="picked.id" :name="picked.name" square /></template>
        <div class="flex gap-2"><UiButton size="sm" class="flex-1" :to="`/workspaces/${picked.id}`">{{ t('workspaces.open') }}</UiButton><UiButton v-if="session.can('platform.support.session')" size="sm" variant="secondary" class="flex-1" @click="asking = true"><UiIcon name="lock" :size="14" />{{ t('access.request') }}</UiButton></div>
        <UiEndPanelSection v-if="picked.needs_look.length" :title="t('workspaces.why')">
          <ul class="flex flex-col gap-1.5"><li v-for="r in picked.needs_look" :key="r" class="flex items-start gap-2 text-warning"><UiIcon name="alert" :size="14" class="mt-1 shrink-0" />{{ t(`workspaces.lookLong.${r}`) }}</li></ul>
        </UiEndPanelSection>
        <UiEndPanelSection :title="t('workspace.account')">
          <HqFacts>
            <HqFact :label="t('workspaces.owner')"><bdi class="break-all">{{ picked.owner_name ?? picked.owner_email ?? '–' }}</bdi></HqFact>
            <HqFact v-if="picked.organization" :label="t('states.labels.organization')" :value="picked.organization.name" />
            <HqFact :label="t('billing.plan')" :value="picked.plan ? w.plan(picked.plan) : t('workspaces.noPlan')" />
            <HqFact :label="t('workspaces.state')"><UiChip :tone="stateTone(picked.state)">{{ stateWord(picked) }}</UiChip></HqFact>
            <HqFact :label="t('workspaces.connected')" :value="`${count('numbers', picked.numbers_active)} · ${count('stores', picked.stores_active)}`" />
            <HqFact :label="t('workspace.membersTitle')">{{ num(picked.members) }}<template v-if="no2fa"> · {{ t('workspace.kpi.no2fa', { n: num(no2fa) }) }}</template></HqFact>
            <HqFact v-if="detail" :label="t('workspaces.conversations')" :value="t('workspaces.openOf', { open: num(detail.inbox?.open), n: num(detail.inbox?.total) })" />
          </HqFacts>
          <p class="mt-2 text-caption text-muted">{{ t('workspaces.id') }} <HqCode :value="picked.id" /></p>
        </UiEndPanelSection>
        <WsSetup v-if="detail" :ws="detail" />
        <p v-else-if="detailFailed" class="text-caption text-muted">{{ t('states.error.workspace') }}</p>
        <UiSkeleton v-else class="h-24 w-full !rounded-card" />
      </UiEndPanel>
    </template>
    <UiSheet v-model="asking" :title="t('access.requestTo', { name: picked?.name ?? '' })" desktop="modal"><p class="mb-3 text-muted">{{ t('access.hint') }}</p><AccessForm v-if="asking && picked" :workspace-id="picked.id" /></UiSheet>
  </UiFrame>
</template>
