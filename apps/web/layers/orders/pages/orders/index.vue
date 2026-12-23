<script setup lang="ts">
import type { components } from '~/types/api'
import { HANDOFF_MAX, ORDER_STATUSES, handoffErrors, hasLabel, isOrderStatus, itemsSummary, mergeFirstPage, paymentKind, needsCourier, withBookings } from '../../utils/orders'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import { phoneFromQuery, phoneSearch } from '../../../contacts/utils/contacts'

type Order = components['schemas']['Order']

// All orders, newest first (W5). Filters live in the URL (?status=, ?fix=1); the customer's number never does (`useOrderSearch()`, #91).
// Ticked orders can be handed to couriers in one go and their labels printed (#195), where couriers are on.
const { t, locale } = useI18n()
const when = useWhen()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { view, mark } = useFeatures()
const governorates = useGovernorates()
useHead({ title: () => `${t('nav.orders')} · ${t('brand.name')}` })

const status = computed({
  get: () => (isOrderStatus(route.query.status) ? route.query.status : 'all'),
  set: (s: string) => router.replace({ query: { ...route.query, status: s === 'all' ? undefined : s } }),
})
const needsFix = computed({
  get: () => route.query.fix === '1',
  set: (v: boolean) => router.replace({ query: { ...route.query, fix: v ? '1' : undefined } }),
})

// The customer's phone, as typed: sent once it has 4 digits (the API's minimum); Arabic digits are fine.
// What the box held when typing paused (or Enter): the list follows this, not every keystroke.
const phoneSettled = useOrderSearch()
// An old link may still carry a number: it is used once and taken out of the address.
if (phoneFromQuery(route.query.phone)) phoneSettled.value = phoneFromQuery(route.query.phone)
const phoneTyped = ref(phoneSettled.value)
const phoneState = computed(() => phoneSearch(phoneTyped.value))
// People without `contacts.pii.view` see phones masked (#85) and can't search by number (403 `pii-required`).
const seesPhones = computed(() => !permsLoaded.value || can('contacts.pii.view'))
const phone = computed(() => { const s = phoneSearch(phoneSettled.value); return s.state === 'ready' && seesPhones.value ? s.phone : '' })
watch(() => route.query.phone, (q) => {
  if (q === undefined) return
  if (phoneFromQuery(q)) phoneTyped.value = phoneSettled.value = phoneFromQuery(q)
  void router.replace({ query: { ...route.query, phone: undefined } })
})
onMounted(() => { if ('phone' in route.query) void router.replace({ query: { ...route.query, phone: undefined } }) })
watch(() => session.workspaceId, () => { phoneTyped.value = phoneSettled.value })

const rows = ref<Order[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const error = ref<ApiError | null>(null)
const selected = ref<string[]>([])
let turn = 0 // which list is on screen: an answer for a filter the person has already left is dropped

async function page(cursor?: string) {
  const res = await call(useApi().GET('/orders', {
    params: { ...inWorkspace(), query: { per_page: 50, ...(isOrderStatus(status.value) ? { status: status.value } : {}), ...(needsFix.value ? { needs_address_fix: true } : {}), ...(phone.value ? { phone: phone.value } : {}), ...(cursor ? { cursor } : {}) } },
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
watch([status, needsFix, phone, () => session.workspaceId], reload, { immediate: true })
const soon = settle(refreshQuietly, 1500)
onRealtime((e) => (e.type === 'order.updated' || e.type === 'resync') && soon())
const waiting = useDelayedLoading(() => loading.value && !rows.value.length)

// ---- the side panel ----
const sideOpen = ref(false)
const statusItems = computed<SideItem[]>(() => [
  { key: 'all', label: t('orders.all'), active: status.value === 'all' },
  ...ORDER_STATUSES.map((s) => ({ key: s, label: t(`order.status.${s}`), active: status.value === s })),
])
const filtered = computed(() => needsFix.value || status.value !== 'all' || !!phone.value)
function clearFilters() {
  phoneTyped.value = phoneSettled.value = ''
  router.replace({ query: { ...route.query, status: undefined, fix: undefined, phone: undefined } })
}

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
  if (result.status !== 'done') toast.info(t('orders.ship.running', { n: ids.length }))
  else if (failed) toast.error(t('orders.ship.some', { booked, failed, why: whyFailed(result.results) }))
  else toast.success(t('orders.ship.done', { n: booked }, booked))
  await refreshQuietly()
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
const columns = computed<TableColumn[]>(() => [
  { id: 'order', label: t('board.col.order'), primary: true },
  { id: 'placed', label: t('orders.date'), class: 'whitespace-nowrap' },
  { id: 'customer', label: t('board.col.customer') },
  { id: 'city', label: t('orders.city') },
  { id: 'amount', label: t('orders.total'), numeric: true },
  { id: 'payment', label: t('create.payment'), class: 'whitespace-nowrap' },
  { id: 'status', label: t('orders.statusCol') },
  { id: 'courier', label: t('orders.courier') },
])
const summary = (o: Order) => itemsSummary(o.items)
const city = (o: Order) => [o.address?.area, governorates.nameOf(o.address?.governorate)].filter(Boolean).join(locale.value === 'ar' ? '، ' : ', ')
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
      <div class="mt-3.5 px-2">
        <UiCheckbox v-model="needsFix" :label="t('orders.needsFix')" :description="t('orders.needsFixHint')" />
        <p class="mt-1 ps-7"><UiHelp :title="t('help.needsFix.title')" :text="t('help.needsFix.body')" :href="helpUrl('address-capture', locale)" /></p>
      </div>
      <UiSideGroup v-if="canReturns" class="mt-3.5" :title="t('orders.after')" :items="[{ key: 'returns', label: t('returns.title'), icon: 'undo', to: '/orders/returns', mark: mark('couriers') }]" />
      <UiSideGroup v-if="canProducts" :title="t('board.also')" :items="[{ key: 'products', label: t('products.title'), icon: 'box', to: '/products', mark: mark('chat_commerce') }]" />
    </template>

    <template #topbar>
      <span v-if="status !== 'all'" class="text-caption text-muted">{{ t(`order.status.${status}`) }}</span>
      <div class="ms-auto flex items-center gap-2">
        <UiHelp :title="t('nav.orders')" :text="t('orders.help')" :href="helpUrl('orders', locale)" />
        <UiButton v-if="canShip" size="sm" variant="secondary" @click="shipReady"><UiIcon name="truck" :size="14" />{{ t('orders.ship.ready') }}</UiButton>
        <UiButton v-if="can('orders.orders.create')" size="sm" to="/orders/new" class="desk:hidden"><UiIcon name="plus" :size="14" />{{ t('orders.create') }}</UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !can('orders.orders.view')" kind="permission" centered class="m-gutter" :title="t('board.denied.title')" :body="t('board.denied.body')" />

    <div v-else class="flex min-h-full flex-col gap-3 py-4 md:px-gutter">
      <div class="flex flex-wrap items-start gap-2 px-gutter md:px-0">
        <UiSearchField v-if="seesPhones" v-model="phoneTyped" class="w-full md:w-72" :label="t('orders.phoneSearch')" :placeholder="t('orders.phoneSearch')" :debounce="350" :hint="phoneState.state === 'short' ? t('contacts.searchShort') : undefined" @search="phoneSettled = $event" />
        <UiFilterChip v-if="needsFix" :label="t('orders.needsFix')" active clearable @clear="needsFix = false" @click="needsFix = false" />
        <UiFilterChip v-if="status !== 'all'" :label="t('orders.statusCol')" :value="t(`order.status.${status}`)" active clearable @clear="status = 'all'" @click="sideOpen = true" />
      </div>

      <UiBulkBar v-if="selected.length && canShip" class="sticky top-0 z-sticky md:rounded-card md:border md:border-line" :count="selected.length" @clear="selected = []">
        <UiButton size="sm" :loading="handoff.running.value" :disabled="!shippable.length" @click="shipPicked"><UiIcon name="truck" :size="14" />{{ t('orders.ship.n', { n: shippable.length }) }}</UiButton>
        <UiButton size="sm" variant="secondary" :to="printable.length ? labelsTo : undefined" :disabled="!printable.length"><UiIcon name="print" :size="14" />{{ t('orders.ship.labels', { n: printable.length }) }}</UiButton>
        <template v-if="handoff.running.value && handoff.progress.value" #note>{{ t('orders.ship.progress', { done: (handoff.progress.value.booked ?? 0) + (handoff.progress.value.failed ?? 0), total: handoff.progress.value.total ?? shippable.length }) }}</template>
        <template v-else-if="shippable.length < selected.length" #note>{{ t('orders.ship.onlyReady', { n: shippable.length, total: selected.length }) }}</template>
      </UiBulkBar>

      <OrderCards v-if="!tablet && rows.length" v-model:selected="selected" :selecting="canShip && selected.length > 0" :rows="rows" :city="city" :has-more="!!next" :loading-more="loading && rows.length > 0" @load-more="loadMore" />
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
        :has-more="!!next"
        :loading-more="loading && rows.length > 0"
        @load-more="loadMore"
      >
        <template #cell-order="{ row: o }">
          <bdi dir="ltr">#{{ orderNo(o.number) }}</bdi>
        </template>
        <template #cell-placed="{ row: o }"><span class="text-muted">{{ when(o.placed_at) }}</span><span class="block text-caption text-muted">{{ t(`board.source.${o.source ?? 'chat'}`) }}</span></template>
        <template #cell-customer="{ row: o }">
          <span class="flex items-center gap-2 stacked:justify-end">
            <UiAvatar :id="o.contact_id" :name="o.customer?.name || '?'" size="xs" class="stacked:hidden" />
            <span class="min-w-0">
              <span class="block font-medium"><bdi class="inline-block max-w-44 truncate align-bottom" :dir="o.customer?.name ? 'auto' : 'ltr'">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi></span>
              <span class="block text-caption text-muted"><bdi class="inline-block max-w-40 truncate align-bottom">{{ summary(o).titles.join(locale === 'ar' ? '، ' : ', ') }}</bdi><template v-if="summary(o).more"> +{{ summary(o).more }}</template></span>
            </span>
          </span>
        </template>
        <template #cell-city="{ row: o }"><bdi class="text-soft">{{ city(o) || '—' }}</bdi></template>
        <template #cell-amount="{ row: o }"><bdi class="font-medium">{{ formatMoney(o.total, locale) }}</bdi></template>
        <template #cell-payment="{ row: o }">{{ t(`orders.pay.${paymentKind(o)}`) }}</template>
        <template #cell-status="{ row: o }">
          <span class="inline-flex flex-wrap items-center gap-1 stacked:justify-end">
            <OrderStatusChip :status="o.status" />
            <UiChip v-if="o.address?.needs_fix || o.next_action === 'fix_address'" tone="warn" icon="alert">{{ t('orders.needsFix') }}</UiChip>
            <UiChip v-if="o.change_request?.status === 'pending'" tone="info">{{ t('ops.change.badge') }}</UiChip>
            <DeliveryChip :status="o.delivery?.status" :order-status="o.status" />
          </span>
        </template>
        <template #cell-courier="{ row: o }"><bdi :class="o.delivery?.courier ? '' : 'text-muted'">{{ o.delivery?.courier || '—' }}</bdi></template>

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
    </div>
  </UiFrame>
</template>
