<script setup lang="ts">
import type { components } from '~/types/api'
import { HANDOFF_MAX, ORDER_STATUSES, handoffErrors, hasLabel, itemsSummary, mergeFirstPage, paymentKind, needsCourier, withBookings } from '../../utils/orders'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import type { DateRange } from '../../../ui/utils/daterange'
import { COURIERS_MAX, PAYMENTS, SOURCES, courierChoices, looksLikePhone, noOrderFilters, orderFilterCount, orderFiltersFrom, orderFiltersTo, orderSearchTerm, ordersQuery, type OrderFilters, type OrderSource, type Payment, type ProfitSign } from '../../utils/list'
import { phoneFromQuery } from '../../../contacts/utils/contacts'

type Order = components['schemas']['Order']

// All orders, newest first (W5). The filters live in the URL (`orderFiltersFrom()`: ?status=, ?pay=, ?courier=, ?src=, ?from=,
// ?to=, ?profit=, ?fix=1); what is searched for never does (`useOrderSearch()`, #91). Each filter shows how many orders it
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
useHead({ title: () => `${t('nav.orders')} · ${t('brand.name')}` })

const filters = computed(() => orderFiltersFrom(route.query))
function setFilters(patch: Partial<OrderFilters>) {
  void router.replace({ query: { ...route.query, ...orderFiltersTo({ ...filters.value, ...patch }) } })
}
const status = computed({
  get: () => filters.value.status ?? 'all',
  set: (s: string) => setFilters({ status: ORDER_STATUSES.find((x) => x === s) ?? null }),
})
const needsFix = computed({ get: () => filters.value.fix, set: (v: boolean) => setFilters({ fix: v }) })
const payment = computed({ get: () => filters.value.payment as string[], set: (v: string[]) => setFilters({ payment: v as Payment[] }) })
const courier = computed({ get: () => filters.value.courier, set: (v: string[]) => setFilters({ courier: v }) })
const profitSign = computed({ get: () => (filters.value.profit ? [filters.value.profit as string] : []), set: (v: string[]) => setFilters({ profit: (v[0] as ProfitSign | undefined) ?? null }) })
const placed = computed<DateRange | null>({
  get: () => (filters.value.from && filters.value.to ? { from: filters.value.from, to: filters.value.to } : null),
  set: (r) => setFilters({ from: r?.from ?? null, to: r?.to ?? null }),
})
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
watch(() => session.workspaceId, () => { typed.value = settled.value })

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
const { data: counts, changed: countsChanged } = useLiveCounts({
  key: () => (known.value && can('orders.orders.view') ? listKey.value : null),
  ask: async () => (await call(useApi().GET('/orders/counts', { params: { ...inWorkspace(), query: query.value } }))).data,
  events: ['order.updated'],
})
const soon = settle(refreshQuietly, 1500)
onRealtime((e) => (e.type === 'order.updated' || e.type === 'resync') && soon())
const waiting = useDelayedLoading(() => loading.value && !rows.value.length)

// ---- the side panel ----
const sideOpen = ref(false)
const statusItems = computed<SideItem[]>(() => {
  const c = counts.value?.status
  const all = c ? Object.values(c).reduce((n, x) => n + x, 0) : null
  return [
    { key: 'all', label: t('orders.all'), active: status.value === 'all', count: all },
    ...ORDER_STATUSES.map((s) => ({ key: s, label: t(`order.status.${s}`), active: status.value === s, count: c?.[s] ?? null, tone: s === 'returned' && (c?.returned ?? 0) > 0 ? 'danger' as const : undefined })),
  ]
})
const paymentOptions = computed(() => PAYMENTS.map((p) => ({ value: p, label: t(`orders.pay.${p}`), count: counts.value?.payment[p] })))
const courierOptions = computed(() => courierChoices(counts.value?.courier, filters.value.courier))
const profitOptions = computed(() => (['profitable', 'loss'] as const).map((p) => ({ value: p, label: t(`orders.profitSign.${p}`), count: counts.value?.profit?.[p], dot: p === 'loss' ? 'bg-danger' : undefined })))
/** The stores orders came from: only the ones that have any, and the chosen one. */
const storeOptions = computed(() => SOURCES.filter((s) => (counts.value?.source[s] ?? 0) > 0 || filters.value.source.includes(s)))
const sourceName = (s: string) => t(`board.source.${s}`)
const storeNow = computed(() => filters.value.source.map(sourceName).join(listJoin.value))
const pickStore = (s: OrderSource) => setFilters({ source: filters.value.source.includes(s) ? filters.value.source.filter((x) => x !== s) : [...filters.value.source, s] })
const listJoin = computed(() => (locale.value === 'ar' ? '، ' : ', '))

const filterCount = computed(() => orderFilterCount(filters.value))
const filtered = computed(() => filterCount.value > 0 || status.value !== 'all' || !!term.value)
function clearFilters() {
  typed.value = settled.value = ''
  setFilters(noOrderFilters())
}
const summaryLine = computed(() => {
  if (!counts.value) return ''
  const n = counts.value.total
  return t(`orders.count.${pluralForm(n, locale.value)}`, { n: formatNumber(n, locale.value) })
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
  ...(placed.value ? [`${formatDate(placed.value.from, locale.value, 'medium')} – ${formatDate(placed.value.to, locale.value, 'medium')}`] : []),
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
  else status.value = 'confirmed'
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
  <UiFrame v-model:side-open="sideOpen" :title="t('nav.orders')" :side-label="t('board.filters')">
    <template #side>
      <UiButton v-if="can('orders.orders.create')" block to="/orders/new"><UiIcon name="plus" :size="16" />{{ t('orders.create') }}</UiButton>
      <div class="mt-3.5 flex min-h-7 items-center justify-between px-2">
        <p class="font-semibold">{{ t('board.filters') }}</p>
        <button v-if="filtered" type="button" class="relative text-caption font-medium text-indigo hit-44 hover:underline" @click="clearFilters">{{ t('board.reset') }}</button>
      </div>
      <UiSideGroup :title="t('orders.status')" :items="statusItems" collapsible @select="(k) => (status = k)" />
      <SideChecks v-model="payment" :title="t('orders.filter.payment')" :options="paymentOptions" data-filter="payment" />
      <SideChecks v-if="courierOptions.length" v-model="courier" :title="t('orders.filter.courier')" :options="courierOptions" :max="COURIERS_MAX" data-filter="courier" />
      <SideChecks v-if="seesProfit" v-model="profitSign" one :title="t('orders.filter.profit')" :options="profitOptions" data-filter="profit" />
      <div class="mt-3.5 px-2">
        <UiCheckbox v-model="needsFix" :label="t('orders.needsFix')" :description="t('orders.needsFixHint')" />
        <p class="mt-1 ps-7"><UiHelp :title="t('help.needsFix.title')" :text="t('help.needsFix.body')" :href="helpUrl('address-capture', locale)" /></p>
      </div>
      <UiSideGroup v-if="canReturns" class="mt-3.5" :title="t('orders.after')" :items="[{ key: 'returns', label: t('returns.title'), icon: 'undo', to: '/orders/returns', mark: mark('couriers') }]" />
      <UiSideGroup v-if="canProducts" :title="t('board.also')" :items="[{ key: 'products', label: t('products.title'), icon: 'box', to: '/products', mark: mark('chat_commerce') }]" />
    </template>

    <template #topbar>
      <span v-if="summaryLine" class="truncate text-caption text-muted" data-orders-total>{{ summaryLine }}<template v-if="status !== 'all'"> · {{ t(`order.status.${status}`) }}</template></span>
      <div class="ms-auto flex items-center gap-2">
        <UiHelp :title="t('nav.orders')" :text="t('orders.help')" :href="helpUrl('orders', locale)" />
        <UiButton v-if="canExport" size="sm" variant="secondary" class="max-md:hidden" aria-haspopup="dialog" data-export-open @click="exporting = true"><UiIcon name="download" :size="14" />{{ t('customers.export.action') }}</UiButton>
        <UiButton v-if="canShip" size="sm" variant="secondary" @click="shipReady"><UiIcon name="truck" :size="14" />{{ t('orders.ship.ready') }}</UiButton>
        <UiButton v-if="can('orders.orders.create')" size="sm" to="/orders/new" class="desk:hidden"><UiIcon name="plus" :size="14" />{{ t('orders.create') }}</UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !can('orders.orders.view')" kind="permission" centered class="m-gutter" :title="t('board.denied.title')" :body="t('board.denied.body')" />

    <div v-else class="flex min-h-full flex-col gap-3 py-4 md:px-gutter">
      <div class="flex flex-wrap items-start gap-2 px-gutter md:px-0">
        <UiSearchField v-model="typed" class="w-full md:w-80" :label="t('orders.search')" :placeholder="t('orders.search')" :debounce="350" :hint="searchHint" @search="settled = $event" />
        <div class="flex min-w-0 flex-wrap items-center gap-2 md:min-h-9">
          <UiDateRange v-model="placed" clearable :label="t('orders.filter.placed')" :today="today" :max="today" />
          <UiMenu v-if="storeOptions.length > 1 || storeNow" :label="t('orders.filter.store')" width="w-56" data-store-filter>
            <template #trigger="{ toggle, attrs }"><UiFilterChip :label="t('orders.filter.store')" :value="storeNow || t('orders.filter.allStores')" :active="!!storeNow" v-bind="attrs" @click="toggle" @clear="setFilters({ source: [] })" /></template>
            <template #default="{ close }">
              <UiMenuItem :checked="!storeNow" @click="setFilters({ source: [] }); close()">{{ t('orders.filter.allStores') }}</UiMenuItem>
              <UiMenuItem v-for="s in storeOptions" :key="s" :checked="filters.source.includes(s)" @click="pickStore(s); close()">
                {{ sourceName(s) }}<template v-if="counts && !filters.source.includes(s)" #end><span class="text-caption text-muted tabular-nums">{{ formatNumber(counts.source[s], locale) }}</span></template>
              </UiMenuItem>
            </template>
          </UiMenu>
          <UiFilterChip v-if="filters.payment.length" :label="t('orders.filter.payment')" :value="filters.payment.length === 1 ? t(`orders.pay.${filters.payment[0]}`) : formatNumber(filters.payment.length, locale)" active clearable @clear="setFilters({ payment: [] })" @click="sideOpen = true" />
          <UiFilterChip v-if="filters.courier.length" :label="t('orders.filter.courier')" :value="filters.courier.length === 1 ? filters.courier[0] : formatNumber(filters.courier.length, locale)" active clearable @clear="setFilters({ courier: [] })" @click="sideOpen = true" />
          <UiFilterChip v-if="query.profit" :label="t(`orders.profitSign.${query.profit}`)" active clearable @clear="setFilters({ profit: null })" @click="sideOpen = true" />
          <UiFilterChip v-if="needsFix" :label="t('orders.needsFix')" active clearable @clear="needsFix = false" @click="needsFix = false" />
          <UiFilterChip v-if="status !== 'all'" :label="t('orders.statusCol')" :value="t(`order.status.${status}`)" active clearable @clear="status = 'all'" @click="sideOpen = true" />
          <button v-if="filterCount > 1" type="button" class="relative text-caption font-medium text-indigo hit-44 hover:underline" @click="clearFilters">{{ t('ui.filters.clear') }}</button>
          <UiButton v-if="canExport" size="sm" variant="ghost" class="md:hidden" aria-haspopup="dialog" @click="exporting = true"><UiIcon name="download" :size="14" />{{ t('customers.export.action') }}</UiButton>
        </div>
      </div>

      <UiBulkBar v-if="selected.length && canShip" class="sticky top-0 z-sticky md:rounded-card md:border md:border-line" :count="selected.length" @clear="selected = []">
        <UiButton size="sm" :loading="handoff.running.value" :disabled="!shippable.length" @click="shipPicked"><UiIcon name="truck" :size="14" />{{ t('orders.ship.n', { n: shippable.length }) }}</UiButton>
        <UiButton size="sm" variant="secondary" :to="printable.length ? labelsTo : undefined" :disabled="!printable.length"><UiIcon name="print" :size="14" />{{ t('orders.ship.labels', { n: printable.length }) }}</UiButton>
        <template v-if="handoff.running.value && handoff.progress.value" #note>{{ t('orders.ship.progress', { done: (handoff.progress.value.booked ?? 0) + (handoff.progress.value.failed ?? 0), total: handoff.progress.value.total ?? shippable.length }) }}</template>
        <template v-else-if="shippable.length < selected.length" #note>{{ t('orders.ship.onlyReady', { n: shippable.length, total: selected.length }) }}</template>
      </UiBulkBar>

      <OrderCards v-if="!tablet && rows.length" v-model:selected="selected" :selecting="canShip && selected.length > 0" :rows="rows" :city="city" :profit="seesProfit" :total="counts?.total ?? null" :has-more="!!next" :loading-more="loading && rows.length > 0" @load-more="loadMore" />
      <UiTable
        v-else
        v-model:selected="selected"
        :class="tablet ? '' : 'mx-gutter'"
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
        :total="counts?.total ?? null"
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
          <UiEmptyState v-if="filtered" variant="filtered" :title="t('orders.empty.filtered')" :body="t('orders.empty.filteredBody')">
            <UiButton variant="secondary" size="sm" @click="clearFilters">{{ t('ui.filters.clear') }}</UiButton>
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
      <OrderExportsDialog v-if="canExport" v-model="exporting" kind="orders" :body="query" :chips="exportChips" :focus="exportId" />
    </div>
  </UiFrame>
</template>
