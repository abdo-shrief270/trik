<script setup lang="ts">
import type { components } from '~/types/api'
import { HANDOFF_MAX, ORDER_STATUSES, handoffErrors, hasLabel, itemsSummary, mergeFirstPage, paymentKind, needsCourier, withBookings } from '../../utils/orders'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import { COURIERS_MAX, NO_REGION, PAYMENTS, SOURCES, REGIONS_MAX, branchChoices, courierChoices, looksLikePhone, noOrderFilters, orderFiltersFrom, orderFiltersOf, orderFiltersTo, orderSearchTerm, orderViewFilters, ordersQuery, regionChoices, type OrderFilters, type ProfitSign } from '../../utils/list'
import { phoneFromQuery } from '../../../contacts/utils/contacts'

type Order = components['schemas']['Order']

// All orders, newest first (W5). The filters live in the URL (`orderFiltersFrom()`: ?status=, ?pay=, ?courier=, ?src=, ?gov=, ?branch=, ?placed= or
// ?from= and ?to=, ?profit=, ?fix=1; ?v= is the saved view that was opened); what is searched for never does (`useOrderSearch()`, #91). Each filter shows how many orders it
// would leave (GET /orders/counts). Ticked orders can be handed to couriers in one go and their labels printed (#195),
// where couriers are on; the list can be exported (`order_exports`; ?export=<id> is the link Trik emails).
const { t, locale } = useI18n()
const when = useWhen()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { view, mark, optIn, loaded: featuresLoaded } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const governorates = useGovernorates()
const branches = useBranches()
useHead({ title: () => `${t('nav.orders')} · ${t('brand.name')}` })

const filters = computed(() => orderFiltersFrom(route.query))
function setFilters(patch: Partial<OrderFilters>, leaveView = false) {
  // another status is not the saved view any more
  const v = leaveView || ('status' in patch && patch.status !== filters.value.status) ? { v: undefined } : {}
  void router.replace({ query: { ...route.query, ...orderFiltersTo({ ...filters.value, ...patch }), ...v } })
}
const status = computed({
  get: () => filters.value.status ?? 'all',
  // from a saved view it is the status as it is: the filters were the view's (also the view's own status: that isn't the view with a change)
  set: (s: string) => setFilters({ ...(inView.value ? noOrderFilters() : {}), status: ORDER_STATUSES.find((x) => x === s) ?? null }, inView.value),
})
const needsFix = computed({ get: () => filters.value.fix, set: (v: boolean) => setFilters({ fix: v }) })
const today = computed(() => todayIn(timeZone.value))
const known = computed(() => permsLoaded.value && featuresLoaded.value)
const seesProfit = computed(() => view('profit') === 'on' && can('profit.finance.read'))

// What is searched for: an order number, a tracking number, a name or a phone. The list follows what the box held when
// typing paused (or Enter), not every keystroke.
const settled = useOrderSearch()
// An old link may still carry a number: it is used once and taken out of the address.
if (phoneFromQuery(route.query.phone)) settled.value = phoneFromQuery(route.query.phone)
const typed = ref(settled.value)
const term = computed(() => orderSearchTerm(settled.value))
// People without `contacts.pii.view` see phones masked (#85): a phone finds nothing for them, so the box says so.
const seesPhones = computed(() => !permsLoaded.value || can('contacts.pii.view'))
const searchHint = computed(() => {
  if (!typed.value.trim()) return undefined
  const now = orderSearchTerm(typed.value)
  if (!now) return t('orders.searchShort')
  return !seesPhones.value && looksLikePhone(now) ? t('orders.searchNoPhone') : undefined
})
watch(() => route.query.phone, (q) => {
  if (q === undefined) return
  if (phoneFromQuery(q)) typed.value = settled.value = phoneFromQuery(q)
  void router.replace({ query: { ...route.query, phone: undefined } })
})
onMounted(() => { if ('phone' in route.query) void router.replace({ query: { ...route.query, phone: undefined } }) })
watch(() => session.workspaceId, (_, was) => {
  typed.value = settled.value
  if (was && filters.value.branch) setFilters({ branch: null }) // the branches are the workspace's own: another one would show nothing
})

const query = computed(() => ordersQuery(filters.value, term.value, { profit: seesProfit.value }))
/** The list's identity. Null while it is not known yet whether this person may filter by profit: the API would refuse, and the whole list with it. */
const listKey = computed(() => (filters.value.profit && !known.value ? null : JSON.stringify(query.value)))

const rows = ref<Order[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const error = ref<ApiError | null>(null)
const selected = ref<string[]>([])
let turn = 0 // which list is on screen: an answer for a filter the person has already left is dropped

async function page(cursor?: string) {
  const res = await call(useApi().GET('/orders', {
    params: { ...inWorkspace(), query: { per_page: 50, ...query.value, ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  const mine = ++turn
  rows.value = []
  next.value = null
  selected.value = []
  loading.value = true
  error.value = null
  if (listKey.value === null) return
  try {
    const r = await page()
    if (mine !== turn) return
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    if (mine === turn) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === turn) loading.value = false
  }
}
async function loadMore() {
  if (!next.value || loading.value) return
  const mine = turn
  loading.value = true
  try {
    const r = await page(next.value)
    if (mine !== turn) return
    rows.value = [...rows.value, ...r.data.filter((o) => !rows.value.some((x) => x.id === o.id))]
    next.value = r.next
  } catch (e) {
    if (mine === turn) toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    if (mine === turn) loading.value = false
  }
}
/** The first page again, quietly (after a handoff, or when orders change elsewhere): rows already loaded, and ticked ones, keep their place. */
async function refreshQuietly() {
  if (loading.value) return
  const mine = turn
  try {
    const r = await page()
    if (mine === turn) rows.value = mergeFirstPage(rows.value, r.data, !!r.next, (id) => selected.value.includes(id))
  } catch {
    // the list on screen stays
  }
}
watch([listKey, () => session.workspaceId], reload, { immediate: true })
// How many orders each filter would leave, under all the others; the total is the list's own.
const { data: counts, current: countsCurrent, changed: countsChanged } = useLiveCounts({
  key: () => (known.value && can('orders.orders.view') ? listKey.value : null),
  ask: async () => (await call(useApi().GET('/orders/counts', { params: { ...inWorkspace(), query: query.value } }))).data,
  areas: ['orders'],
})
useLive('orders', refreshQuietly, { when: () => listKey.value !== null })
const waiting = useDelayedLoading(() => loading.value && !rows.value.length)

// ---- the side panel ----
const sideOpen = ref(false)
const statusItems = computed<SideItem[]>(() => {
  const c = counts.value?.status
  const all = c ? Object.values(c).reduce((n, x) => n + x, 0) : null
  return [
    { key: 'all', label: t('orders.all'), active: !inView.value && status.value === 'all', count: all },
    ...ORDER_STATUSES.map((s) => ({ key: s, label: t(`order.status.${s}`), active: !inView.value && status.value === s, count: c?.[s] ?? null, tone: s === 'returned' && (c?.returned ?? 0) > 0 ? 'danger' as const : undefined })),
  ]
})
/** The stores orders came from: only the ones that have any, and the chosen ones. */
const storeOptions = computed(() => SOURCES.filter((s) => (counts.value?.source[s] ?? 0) > 0 || filters.value.source.includes(s)))
const sourceName = (s: string) => t(`board.source.${s}`)
const listJoin = computed(() => (locale.value === 'ar' ? '، ' : ', '))

// ---- the filters: in the side panel, in a phone's sheet, and as chips above the list ----
const placedFilter = usePlacedFilter({ get: () => filters.value, set: setFilters, today: () => today.value, title: () => t('orders.filter.placed') })
const placed = placedFilter.range
const regions = computed(() => (governorates.options.value.length ? regionChoices(counts.value?.governorate, governorates.options.value, filters.value.governorate, t('board.noGovernorate')) : []))
const all = computed<FilterField[]>(() => [
  placedFilter.field.value,
  { id: 'governorate', title: t('board.governorate'), many: true, max: REGIONS_MAX, limit: 5, options: regions.value, more: t('board.allGovernorates', { n: formatNumber(regions.value.length - 1, locale.value) }) },
  { id: 'branch', title: t('branches.one'), many: false, limit: 5, options: branchChoices(counts.value?.branch, branches.branches.value) },
  { id: 'payment', title: t('orders.filter.payment'), many: true, options: PAYMENTS.map((p) => ({ value: p, label: t(`orders.pay.${p}`), count: counts.value?.payment[p] })) },
  { id: 'courier', title: t('orders.filter.courier'), many: true, max: COURIERS_MAX, options: courierChoices(counts.value?.courier, filters.value.courier) },
  { id: 'source', title: t('orders.filter.store'), many: true, options: storeOptions.value.length > 1 || filters.value.source.length ? storeOptions.value.map((s) => ({ value: s, label: sourceName(s), count: counts.value?.source[s] })) : [] },
  { id: 'profit', title: t('orders.filter.profit'), many: false, options: seesProfit.value ? (['profitable', 'loss'] as const).map((p) => ({ value: p, label: t(`orders.profitSign.${p}`), count: counts.value?.profit?.[p], dot: p === 'loss' ? 'bg-danger' : undefined })) : [] },
  { id: 'also', title: t('orders.filter.also'), many: true, options: [{ value: 'fix', label: t('orders.needsFix') }], hint: t('orders.needsFixHint') },
])
/** What is offered. What is on keeps its chip without it (the governorates' names didn't come): nothing narrows the list unseen. */
const fields = computed(() => all.value.filter((f) => f.options.length))
const chosen = computed<Chosen>(() => ({
  placed: [placedFilter.value.value], governorate: filters.value.governorate, branch: filters.value.branch ? [filters.value.branch] : [], payment: filters.value.payment, courier: filters.value.courier, source: filters.value.source,
  profit: query.value.profit ? [query.value.profit] : [], also: needsFix.value ? ['fix'] : [],
}))
const applied = computed(() => appliedFilters(all.value, chosen.value, nameOf))
/** On a wider screen the dates have their own button beside the chips. */
const chips = computed(() => applied.value.filter((a) => filterOf(a.id).field !== 'placed'))
const quick = computed(() => shortcuts(fields.value, chosen.value, [['placed', 'today'], ...regions.value.slice(0, 1).map((r) => ['governorate', r.value] as const), ['payment', 'deposit'], ['also', 'fix'], ['placed', 'yesterday']]))
/** What a press on a value changes (the days are placedFilter's). */
function patchOf(id: string, value: string): Partial<OrderFilters> {
  if (id === 'also') return { fix: !needsFix.value }
  if (id === 'profit') return { profit: filters.value.profit === value ? null : value as ProfitSign }
  if (id === 'branch') return { branch: filters.value.branch === value ? null : value }
  const field = all.value.find((f) => f.id === id)
  return field ? { [id]: pressValue(chosen.value[id] ?? [], value, field) } : {}
}
const press = (id: string, value: string) => (id === 'placed' ? placedFilter.press(value) : setFilters(patchOf(id, value)))
const pressId = (id: string) => press(filterOf(id).field, filterOf(id).value)
/** What taking off one of the filters that are on changes, by its chip's id. */
const withoutOne = (id: string): Partial<OrderFilters> => (filterOf(id).field === 'placed' ? { placed: null, from: null, to: null } : patchOf(filterOf(id).field, filterOf(id).value))
/** A chip's ×; "q" is what was searched for, which an empty list names too. */
const remove = (id: string) => (id === 'q' ? clearSearch() : setFilters(withoutOne(id)))
const sheet = ref(false)
const clearSearch = () => { typed.value = settled.value = '' }
/** The status stays: it is the list's one choice, not a filter. */
const clearFilters = () => setFilters({ ...noOrderFilters(), status: filters.value.status })
const narrowing = computed(() => [...applied.value, ...(term.value ? [{ id: 'q', label: `"${term.value}"` }] : [])])
function clearAll() {
  clearSearch()
  clearFilters()
}

// ---- saved views: the one the list shows now stands in for its status (its own row, or tab) ----
const saved = useListViews('orders')
const viewsOpen = ref(false)
const sees = computed(() => ({ profit: seesProfit.value }))
const now = computed(() => orderViewFilters(filters.value, today.value, sees.value))
const openedView = computed(() => saved.views.value.find((v) => v.id === route.query.v) ?? null)
const activeView = computed(() => viewOnScreen(saved.views.value.filter((v) => v.usable), (v) => sameFilters(orderViewFilters(orderFiltersOf(v.filters), today.value, sees.value), now.value), openedView.value?.id))
const inView = computed(() => !!activeView.value && applied.value.length > 0)
const viewAddress = (v: ListView) => ({ path: '/orders', query: { ...orderFiltersTo(orderFiltersOf(v.filters)), v: v.id } })
const openView = (v: ListView) => void router.replace(viewAddress(v))
/** A view in words: its status, then what narrows it. */
function describe(f: OrderFilters): string[] {
  const days = placedFilter.describe(f)
  return [
    t('orders.statusIs', { name: f.status ? t(`order.status.${f.status}`) : t('orders.all') }), ...(days ? [days] : []),
    ...appliedFilters(all.value, { governorate: f.governorate, branch: f.branch ? [f.branch] : [], payment: f.payment, courier: f.courier, source: f.source, profit: f.profit ? [f.profit] : [], also: f.fix ? ['fix'] : [] }, nameOf).map((a) => a.label),
  ]
}
/** The words of a value the filters don't offer here (now). */
function nameOf(field: string, value: string): string {
  if (field === 'governorate') return value === NO_REGION ? t('board.noGovernorate') : governorates.nameOf(value) ?? value
  if (field === 'profit') return t(`orders.profitSign.${value}`) // a view saved while this person saw profit
  if (field === 'branch') return branches.nameOf(value) ?? t(branches.known.value ? 'branches.gone' : 'branches.one') // a role that may not see branches still opens a shared view
  return field === 'source' ? sourceName(value) : value
}
const describeView = (v: ListView) => describe(orderFiltersOf(v.filters))
const tab = computed({
  get: () => (inView.value && activeView.value ? activeView.value.id : status.value),
  set: (id: string) => { const v = saved.views.value.find((x) => x.id === id); if (v) openView(v); else status.value = id },
})
const tabs = computed(() => [...statusItems.value.map((i) => ({ id: i.key, label: i.label, count: i.count ?? undefined })), ...saved.views.value.filter((v) => v.usable).map((v) => ({ id: v.id, label: v.name, icon: 'star' as const }))])
/** How many orders the filters leave: what is loaded once that is all of them, else the count for these filters. Null until it is known: never the count of the filters before. */
const total = computed(() => {
  if (error.value) return null
  if (!loading.value && !next.value) return rows.value.length
  return countsCurrent.value ? counts.value?.total ?? null : null
})
/** The same in words ("9 orders"). */
const countWords = (n: number) => t(`orders.count.${pluralForm(n, locale.value)}`, { n: formatNumber(n, locale.value) })
const summaryLine = computed(() => (total.value === null ? '' : countWords(total.value)))
/** What comes back to an empty list without each of its last filters. */
const leaves = useWaysOut({
  key: () => (narrowing.value.length && listKey.value !== null && !loading.value && !error.value && !rows.value.length ? listKey.value : null),
  applied: () => narrowing.value,
  fresh: () => counts.value,
  ask: async (id) => {
    const query = id === 'q' ? ordersQuery(filters.value, null, sees.value) : ordersQuery({ ...filters.value, ...withoutOne(id) }, term.value, sees.value)
    const n = (await call(useApi().GET('/orders/counts', { params: { ...inWorkspace(), query } }))).data.total
    return { n, words: countWords(n) }
  },
})

// ---- the spreadsheet (feature `order_exports`, owners and admins) ----
const canExport = computed(() => optIn('order_exports') && can('orders.orders.export'))
const exportId = computed(() => (typeof route.query.export === 'string' ? route.query.export : null))
const exporting = ref(false)
watch([exportId, canExport], ([id, may]) => { if (id && may) exporting.value = true }, { immediate: true })
watch(exporting, (on) => { if (!on && route.query.export !== undefined) void router.replace({ query: { ...route.query, export: undefined } }) })
/** The emailed link, for someone who may not export here (another role, or it was turned off): say so once. */
watch([exportId, known], ([id, ready]) => { if (id && ready && !canExport.value) toast.info(t('orders.export.lost')) }, { immediate: true })
const exportChips = computed(() => [
  ...(status.value !== 'all' ? [t(`order.status.${status.value}`)] : []),
  ...(needsFix.value ? [t('orders.needsFix')] : []),
  ...(query.value.payment ? filters.value.payment.map((p) => t(`orders.pay.${p}`)) : []),
  ...filters.value.courier,
  ...(query.value.source ? filters.value.source.map(sourceName) : []),
  ...filters.value.governorate.map((g) => nameOf('governorate', g)),
  ...(filters.value.branch ? [nameOf('branch', filters.value.branch)] : []),
  ...(placed.value ? [placedFilter.describe(filters.value)] : []),
  ...(query.value.profit ? [t(`orders.profitSign.${query.value.profit}`)] : []),
  ...(term.value ? [`"${term.value}"`] : []),
])

// ---- shipping from the list (#195), where couriers are on ----
const canShip = computed(() => view('couriers') === 'on' && can('couriers.shipments.create'))
// a locked or coming feature keeps its place with a mark; its page says what it is
/** The catalogue (W17) sits under Orders. */
const canProducts = computed(() => can('commerce.catalog.view') && view('chat_commerce') !== 'hidden')
const canReturns = computed(() => view('couriers') !== 'hidden')
const handoff = useHandoff()
const picked = computed(() => rows.value.filter((o) => selected.value.includes(o.id)))
// one handoff and one page of labels take 100: the buttons say how many go now, the others stay ticked
const shippable = computed(() => picked.value.filter(needsCourier).slice(0, HANDOFF_MAX))
const printable = computed(() => picked.value.filter(hasLabel).slice(0, HANDOFF_MAX))
const explainOps = useReturnError()
const whyFailed = (results: Parameters<typeof handoffErrors>[0]) => handoffErrors(results).slice(0, 2).map((code) => explainOps(new ApiError({ status: code === 'not-found' ? 404 : 409, code })).replace(/[.。]$/, '')).join(locale.value === 'ar' ? '، ' : '; ')
async function shipPicked() {
  const ids = shippable.value.map((o) => o.id)
  const workspace = session.workspaceId
  const result = await handoff.ship(ids)
  if (session.workspaceId !== workspace) return
  if (!result) return void toast.error(explainOps(handoff.error.value))
  rows.value = withBookings(rows.value, result.results)
  const booked = result.results?.filter((r) => r.status === 'booked' || r.status === 'existing').length ?? result.booked ?? 0
  const failed = result.failed ?? 0
  if (result.status !== 'done') toast.info(t('orders.ship.running', { n: ids.length }, ids.length))
  else if (failed) toast.error(t('orders.ship.some', { booked, failed, why: whyFailed(result.results) }))
  else toast.success(t('orders.ship.done', { n: booked }, booked))
  await refreshQuietly()
  countsChanged()
}
/** "Ship ready orders": the confirmed orders, with every one that has no shipment yet ticked. */
const pickReady = ref(false)
function shipReady() {
  pickReady.value = true
  if (status.value === 'confirmed') tickReady()
  else setFilters({ status: 'confirmed' })
}
function tickReady() {
  pickReady.value = false
  selected.value = rows.value.filter(needsCourier).map((o) => o.id).slice(0, 100)
  if (!selected.value.length) toast.info(t('orders.ship.none'))
}
watch(loading, (now) => { if (!now && pickReady.value && status.value === 'confirmed') tickReady() })
const labelsTo = computed(() => ({ path: '/orders/labels', query: { ids: printable.value.map((o) => o.id).join(',') } }))

const tablet = useMediaQuery(FRAME_QUERY.tablet)
/** Room for every column (as drawn, 1440 px). Under it the payment sits below the total and the courier below the status, so nothing scrolls sideways. */
const roomy = useMediaQuery('(min-width: 90rem)')
const columns = computed<TableColumn[]>(() => [
  { id: 'order', label: t('board.col.order'), primary: true },
  { id: 'placed', label: t('orders.date'), class: 'whitespace-nowrap' },
  { id: 'customer', label: t('board.col.customer') },
  { id: 'city', label: t('orders.city') },
  { id: 'amount', label: t('orders.total'), numeric: true },
  ...(roomy.value ? [{ id: 'payment', label: t('create.payment') }] : []),
  { id: 'status', label: t('orders.statusCol') },
  ...(roomy.value ? [{ id: 'courier', label: t('orders.courier') }] : []),
  ...(seesProfit.value ? [{ id: 'profit', label: t('orders.netProfit'), numeric: true }] : []),
])
const summary = (o: Order) => itemsSummary(o.items)
const city = (o: Order) => [o.address?.area, governorates.nameOf(o.address?.governorate)].filter(Boolean).join(listJoin.value)
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" :title="t('nav.orders')" :side-label="t(tablet ? 'board.filters' : 'orders.menu')">
    <template #side>
      <UiButton v-if="can('orders.orders.create')" block to="/orders/new"><UiIcon name="plus" :size="16" />{{ t('orders.create') }}</UiButton>
      <UiSideGroup class="mt-3.5" :title="t('orders.status')" :items="statusItems" collapsible @select="(k) => (status = k)" />
      <SavedViews class="mt-3.5" list="orders" :active="inView ? activeView?.id ?? null : null" :to="viewAddress" @manage="viewsOpen = true" />
      <UiFilterSide v-if="tablet" :fields="fields" :chosen="chosen" @press="press" @clear="clearFilters">
        <p class="mt-1 px-2"><UiHelp :title="t('help.needsFix.title')" :text="t('help.needsFix.body')" :href="helpUrl('address-capture', locale)" /></p>
      </UiFilterSide>
      <UiSideGroup v-if="canReturns" class="mt-3.5" :title="t('orders.after')" :items="[{ key: 'returns', label: t('returns.title'), icon: 'undo', to: '/orders/returns', mark: mark('couriers') }]" />
      <UiSideGroup v-if="canProducts" :title="t('board.also')" :items="[{ key: 'products', label: t('products.title'), icon: 'box', to: '/products', mark: mark('chat_commerce') }]" />
    </template>

    <template #topbar>
      <span v-if="summaryLine" class="truncate text-caption text-muted" data-orders-total>{{ summaryLine }}<template v-if="status !== 'all'"> · {{ t(`order.status.${status}`) }}</template></span>
      <div class="ms-auto flex items-center gap-2">
        <UiHelp :title="t('nav.orders')" :text="t('orders.help')" :href="helpUrl('orders', locale)" />
        <UiButton v-if="canExport" size="sm" variant="secondary" class="max-md:hidden" aria-haspopup="dialog" data-export-open @click="exporting = true"><UiIcon name="download" :size="14" />{{ t('customers.export.action') }}</UiButton>
        <UiButton v-if="canExport" size="sm" variant="ghost" class="md:hidden" icon="download" :label="t('customers.export.action')" aria-haspopup="dialog" @click="exporting = true" />
        <UiButton size="sm" variant="secondary" class="max-desk:hidden" aria-haspopup="dialog" data-save-view-top @click="viewsOpen = true"><UiIcon name="star" :size="14" />{{ t('views.button') }}</UiButton>
        <UiButton v-if="canShip" size="sm" variant="secondary" @click="shipReady"><UiIcon name="truck" :size="14" />{{ t('orders.ship.ready') }}</UiButton>
        <UiButton v-if="can('orders.orders.create')" size="sm" to="/orders/new" class="desk:hidden"><UiIcon name="plus" :size="14" />{{ t('orders.create') }}</UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !can('orders.orders.view')" kind="permission" centered class="m-gutter" :title="t('board.denied.title')" :body="t('board.denied.body')" />

    <div v-else class="flex min-h-full flex-col gap-3 pb-4 md:px-gutter md:pt-4">
      <UiTabs v-if="!tablet" id="orders-status" v-model="tab" class="px-gutter" :label="t('orders.status')" :tabs="tabs" data-status-tabs />
      <div class="flex flex-col gap-2.5 px-gutter md:px-0">
        <UiFilterSearch v-model="typed" class="w-full md:w-96" :fields="fields" :chosen="chosen" :label="t('orders.search')" :placeholder="t('orders.search')" :debounce="350" :hint="searchHint" @search="settled = $event" @press="press" />
        <UiFilterBar v-if="!tablet" button :applied="applied" :shortcuts="quick" :total="summaryLine" :note="saved.sharedWords(inView ? activeView : null)" @open="sheet = true" @remove="remove" @press="pressId" @clear="clearFilters" />
        <UiFilterBar v-else :applied="chips" @remove="remove" @clear="clearFilters"><UiDateRange v-model="placed" clearable :label="t('orders.filter.placed')" :today="today" :max="today" /></UiFilterBar>
      </div>
      <UiFilterSheet v-if="!tablet" v-model="sheet" :fields="fields" :chosen="chosen" :done="summaryLine ? t('ui.filters.show', { count: summaryLine }) : t('shell.filters.done')" @press="press" @clear="clearFilters">
        <template #action><UiButton size="sm" variant="ghost" aria-haspopup="dialog" data-save-view @click="viewsOpen = true"><UiIcon name="star" :size="14" />{{ t('views.asView') }}</UiButton></template>
        <section class="mt-3.5"><h3 class="pb-1.5 text-caption font-semibold">{{ t('ui.dateRange.other') }}</h3><UiDateRange v-model="placed" clearable :label="t('orders.filter.placed')" :today="today" :max="today" /></section>
      </UiFilterSheet>

      <UiBulkBar v-if="selected.length && canShip" class="sticky top-0 z-sticky md:rounded-card md:border md:border-line" :count="selected.length" @clear="selected = []">
        <UiButton size="sm" :loading="handoff.running.value" :disabled="!shippable.length" @click="shipPicked"><UiIcon name="truck" :size="14" />{{ t('orders.ship.n', { n: shippable.length }) }}</UiButton>
        <UiButton size="sm" variant="secondary" :to="printable.length ? labelsTo : undefined" :disabled="!printable.length"><UiIcon name="print" :size="14" />{{ t('orders.ship.labels', { n: printable.length }) }}</UiButton>
        <template v-if="handoff.running.value && handoff.progress.value" #note>{{ t('orders.ship.progress', { done: (handoff.progress.value.booked ?? 0) + (handoff.progress.value.failed ?? 0), total: handoff.progress.value.total ?? shippable.length }) }}</template>
        <template v-else-if="shippable.length < selected.length" #note>{{ t('orders.ship.onlyReady', { n: shippable.length, total: selected.length }) }}</template>
      </UiBulkBar>

      <div class="contents" v-bind="tablet ? {} : { 'id': tabPanelId('orders-status', tab), 'role': 'tabpanel', 'aria-labelledby': tabDomId('orders-status', tab) }">
        <OrderCards v-if="!tablet && rows.length" v-model:selected="selected" :selecting="canShip && selected.length > 0" :rows="rows" :city="city" :profit="seesProfit" :total="total" :has-more="!!next" :loading-more="loading && rows.length > 0" @load-more="loadMore" />
        <UiTable
          v-else
          v-model:selected="selected"
          :class="tablet ? '' : 'mx-4 sm:mx-5'"
          :caption="status === 'all' ? t('orders.all') : t(`order.status.${status}`)"
          :columns="columns"
          :rows="rows"
          stack
          :stack-below="760"
          :selectable="canShip"
          :row-label="(o) => t('board.rowLabel', { n: orderNo(o.number) })"
          :loading="waiting || (loading && !rows.length)"
          :error="!!error"
          :skeleton-rows="8"
          :row-to="(o) => `/orders/${o.id}`"
          :loaded="rows.length"
          :total="total"
          :has-more="!!next"
          :loading-more="loading && rows.length > 0"
          @load-more="loadMore"
        >
          <template #cell-order="{ row: o }">
            <bdi dir="ltr">#{{ orderNo(o.number) }}</bdi>
          </template>
          <template #cell-placed="{ row: o }"><span class="text-muted">{{ when.cell(o.placed_at) }}</span><span class="block text-caption text-muted">{{ t(`board.source.${o.source ?? 'chat'}`) }}</span></template>
          <template #cell-customer="{ row: o }">
            <span class="flex items-center gap-2 stacked:justify-end">
              <UiAvatar :id="o.contact_id" :name="o.customer?.name || '?'" size="xs" class="max-2xl:hidden stacked:hidden" />
              <span class="min-w-0">
                <span class="block font-medium"><bdi class="inline-block max-w-44 truncate align-bottom unstacked:max-w-36" :dir="o.customer?.name ? 'auto' : 'ltr'">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi></span>
                <span class="block text-caption text-muted"><bdi class="inline-block max-w-40 truncate align-bottom unstacked:max-w-36">{{ summary(o).titles.join(locale === 'ar' ? '، ' : ', ') }}</bdi><template v-if="summary(o).more"> +{{ summary(o).more }}</template></span>
              </span>
            </span>
          </template>
          <template #cell-city="{ row: o }"><bdi class="text-soft">{{ city(o) || '—' }}</bdi></template>
          <template #cell-amount="{ row: o }"><bdi class="whitespace-nowrap font-medium">{{ formatMoney(o.total, locale) }}</bdi><span v-if="!roomy" class="block text-caption text-muted">{{ t(`orders.pay.${paymentKind(o)}`) }}</span></template>
          <template #cell-payment="{ row: o }">{{ t(`orders.pay.${paymentKind(o)}`) }}</template>
          <template #cell-status="{ row: o }">
            <span class="inline-flex flex-wrap items-center gap-1 stacked:justify-end">
              <OrderStatusChip :status="o.status" />
              <UiChip v-if="o.address?.needs_fix || o.next_action === 'fix_address'" tone="warn" icon="alert">{{ t('orders.needsFix') }}</UiChip>
              <UiChip v-if="o.change_request?.status === 'pending'" tone="info">{{ t('ops.change.badge') }}</UiChip>
              <DeliveryChip :status="o.delivery?.status" :order-status="o.status" />
            </span>
            <span v-if="!roomy && o.delivery?.courier" class="mt-0.5 block text-caption text-muted"><span class="sr-only">{{ t('orders.courier') }}: </span><bdi>{{ o.delivery.courier }}</bdi></span>
          </template>
          <template #cell-courier="{ row: o }"><bdi :class="o.delivery?.courier ? '' : 'text-muted'">{{ o.delivery?.courier || '—' }}</bdi></template>
          <template #cell-profit="{ row: o }"><NetProfit :profit="o.net_profit" below /></template>

          <template #error>
            <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" support-to="/support" @retry="reload" />
          </template>
          <template #empty>
            <UiFilterNone v-if="narrowing.length" :title="t('orders.empty.filtered')" :applied="narrowing" :leaves="leaves" @remove="remove" @clear="clearAll" />
            <UiEmptyState v-else-if="status !== 'all'" :title="t('orders.empty.status')" :body="t('orders.empty.statusBody')">
              <UiButton variant="secondary" size="sm" @click="status = 'all'">{{ t('orders.all') }}</UiButton>
            </UiEmptyState>
            <UiEmptyState
              v-else
              variant="first-run"
              art="parcel"
              :title="t('orders.empty.title')"
              :body="t('orders.empty.body')"
              :steps="[t('orders.empty.step1'), t('orders.empty.step2')]"
              :learn-more-href="helpUrl('orders', locale)"
              :learn-more-label="t('orders.empty.guide')"
            >
              <SetupHint :needs="['store']">
                <UiButton v-if="can('commerce.stores.manage')" to="/settings/stores" size="sm">{{ t('orders.empty.connect') }}</UiButton>
              </SetupHint>
              <UiButton v-if="can('orders.orders.create')" to="/orders/new" variant="secondary" size="sm"><UiIcon name="plus" :size="14" />{{ t('orders.new') }}</UiButton>
            </UiEmptyState>
          </template>
        </UiTable>
      </div>
      <ViewsDialog v-model="viewsOpen" list="orders" :now="{ filters: now }" :keeps="describe(filters)" :not-kept="term" :describe="describeView" :active="activeView?.id ?? null" :opened="openedView?.id === activeView?.id ? null : openedView" @apply="openView" />
      <OrderExportsDialog v-if="canExport" v-model="exporting" kind="orders" :body="query" :chips="exportChips" :focus="exportId" />
    </div>
  </UiFrame>
</template>
