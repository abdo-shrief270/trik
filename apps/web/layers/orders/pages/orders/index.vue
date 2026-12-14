<script setup lang="ts">
import type { components } from '~/types/api'
import { ORDER_STATUSES, isOrderStatus, itemsSummary } from '../../utils/orders'
import { orderTone } from '../../../inbox/utils/inbox'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { phoneFromQuery, phoneSearch } from '../../../contacts/utils/contacts'

type Order = components['schemas']['Order']

// All orders, newest first. Filters live in the URL (?status=, ?fix=1, ?phone= for a customer's number, #91).
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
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
const phoneTyped = ref(phoneFromQuery(route.query.phone))
const phoneState = computed(() => phoneSearch(phoneTyped.value))
// What the box held when typing paused (or Enter): the list follows this, not every keystroke.
const phoneSettled = ref(phoneTyped.value)
// People without `contacts.pii.view` see phones masked (#85) and can't search by number (403 `pii-required`).
const seesPhones = computed(() => !permsLoaded.value || can('contacts.pii.view'))
const phone = computed(() => { const s = phoneSearch(phoneSettled.value); return s.state === 'ready' && seesPhones.value ? s.phone : '' })
watch(phone, (p) => router.replace({ query: { ...route.query, phone: p || undefined } }))
// A link from the contacts list (or Back) changes the address, not the box: follow it.
watch(() => route.query.phone, (q) => { if (phoneFromQuery(q) !== phone.value) phoneTyped.value = phoneSettled.value = phoneFromQuery(q) })

const rows = ref<Order[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const error = ref<ApiError | null>(null)

async function page(cursor?: string) {
  const res = await call(useApi().GET('/orders', {
    params: { ...inWorkspace(), query: { per_page: 50, ...(isOrderStatus(status.value) ? { status: status.value } : {}), ...(needsFix.value ? { needs_address_fix: true } : {}), ...(phone.value ? { phone: phone.value } : {}), ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  rows.value = []
  next.value = null
  loading.value = true
  error.value = null
  try {
    const r = await page()
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    loading.value = false
  }
}
async function loadMore() {
  if (!next.value || loading.value) return
  loading.value = true
  try {
    const r = await page(next.value)
    rows.value = [...rows.value, ...r.data.filter((o) => !rows.value.some((x) => x.id === o.id))]
    next.value = r.next
  } finally {
    loading.value = false
  }
}
watch([status, needsFix, phone, () => session.workspaceId], reload, { immediate: true })

const groups = computed(() => [{
  id: 'status',
  label: t('orders.status'),
  items: [{ id: 'all', label: t('orders.all') }, ...ORDER_STATUSES.map((s) => ({ id: s, label: t(`order.status.${s}`) }))],
}])
const placed = (iso?: string) => (iso ? `${shortTime(iso, locale.value)}` : '')

// From `2xl` the filter column carries the page title and the statuses; below it the page does (title, status chips, a filter sheet).
const desktop = useBreakpoint('2xl')
const filtersOpen = ref(false)
const statusChip = chipModel(status)
const statusChips = computed(() => groups.value[0]!.items)
const filterCount = computed(() => (needsFix.value ? 1 : 0))
const filtered = computed(() => needsFix.value || status.value !== 'all' || !!phone.value)
function clearFilters() {
  phoneTyped.value = phoneSettled.value = ''
  router.replace({ query: { ...route.query, status: undefined, fix: undefined, phone: undefined } })
}

const columns = computed<TableColumn[]>(() => [
  { id: 'order', label: t('board.col.order'), primary: true },
  { id: 'customer', label: t('board.col.customer') },
  { id: 'items', label: t('orders.items'), class: 'unstacked:max-w-52' },
  { id: 'amount', label: t('board.col.amount'), numeric: true },
  { id: 'status', label: t('orders.statusCol') },
  { id: 'placed', label: t('orders.placed'), class: 'whitespace-nowrap' },
])
const summary = (o: Order) => itemsSummary(o.items)
</script>

<template>
  <div class="flex min-h-0 flex-1">
    <AppFilterPanel v-model="status" v-model:open="filtersOpen" heading-tag="h1" from="2xl" :title="t('nav.orders')" :groups="groups" :count="filterCount" @clear="clearFilters">
      <div class="mx-2 mt-6 border-t border-line pt-5">
        <UiCheckbox v-model="needsFix" :label="t('orders.needsFix')" :description="t('orders.needsFixHint')" />
        <p class="mt-2 ps-8"><UiHelp :title="t('help.needsFix.title')" :text="t('help.needsFix.body')" :href="helpUrl('address-capture', locale)" /></p>
      </div>
    </AppFilterPanel>

    <section class="flex min-w-0 flex-1 flex-col px-gutter pt-5 pb-6 lg:pt-6" :aria-label="t('nav.orders')">
      <AppListHeader :title="!desktop ? t('nav.orders') : status === 'all' ? t('orders.all') : t(`order.status.${status}`)" :tag="desktop ? 'h2' : 'h1'" :help-href="helpUrl('orders', locale)">
        <template #actions>
          <AppFilterButton from="2xl" :count="filterCount" @click="filtersOpen = true" />
          <UiButton v-if="can('orders.orders.create')" to="/orders/new" size="sm"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton>
        </template>
        <UiFilterChips v-if="!desktop" v-model="statusChip" :label="t('orders.status')" :chips="statusChips" />
      </AppListHeader>

      <div v-if="seesPhones" class="mb-3 max-w-sm">
        <UiSearchField v-model="phoneTyped" :label="t('orders.phoneSearch')" :placeholder="t('orders.phoneSearch')" :debounce="350" :hint="phoneState.state === 'short' ? t('contacts.searchShort') : undefined" @search="phoneSettled = $event" />
      </div>

      <UiTable
        :caption="status === 'all' ? t('orders.all') : t(`order.status.${status}`)"
        :columns="columns"
        :rows="rows"
        stack
        :stack-below="840"
        sticky
        :loading="loading && !rows.length"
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
          <span class="text-caption font-normal text-muted stacked:ms-2 unstacked:block">{{ t(`board.source.${o.source ?? 'chat'}`) }}</span>
        </template>
        <template #cell-customer="{ row: o }">
          <span class="block font-medium"><bdi>{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi></span>
          <span class="block text-caption text-muted"><bdi>{{ governorates.nameOf(o.address?.governorate) ?? o.address?.area ?? '' }}</bdi></span>
        </template>
        <template #cell-items="{ row: o }">
          <span class="block truncate"><bdi>{{ summary(o).titles.join('، ') }}</bdi><template v-if="summary(o).more"> +{{ summary(o).more }}</template></span>
          <span class="block text-caption text-muted">{{ t('orders.pieces', { n: summary(o).count }, summary(o).count) }}</span>
        </template>
        <template #cell-amount="{ row: o }"><bdi class="font-medium">{{ formatMoney(o.total, locale) }}</bdi></template>
        <template #cell-status="{ row: o }">
          <span class="inline-flex flex-wrap items-center gap-1.5 stacked:justify-end">
            <UiBadge :tone="orderTone(o.status)"><BrandMark v-if="o.status === 'confirmed'" tone="ink" :size="18" />{{ t(`order.status.${o.status}`) }}</UiBadge>
            <UiBadge v-if="o.address?.needs_fix || o.next_action === 'fix_address'" tone="warning"><UiIcon name="alert" :size="13" />{{ t('orders.needsFix') }}</UiBadge>
            <UiBadge v-if="o.change_request?.status === 'pending'" tone="warning">{{ t('ops.change.badge') }}</UiBadge>
            <DeliveryChip :status="o.delivery?.status" />
          </span>
        </template>
        <template #cell-placed="{ row: o }"><span class="text-muted">{{ placed(o.placed_at) }}</span></template>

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
            icon="orders"
            :title="t('orders.empty.title')"
            :body="t('orders.empty.body')"
            :steps="[t('orders.empty.step1'), t('orders.empty.step2')]"
            :learn-more-href="helpUrl('orders', locale)"
            :learn-more-label="t('orders.empty.guide')"
          >
            <SetupHint :needs="['store']">
              <UiButton v-if="can('commerce.stores.manage')" to="/settings/stores" size="sm">{{ t('orders.empty.connect') }}</UiButton>
            </SetupHint>
            <UiButton v-if="can('orders.orders.create')" to="/orders/new" variant="secondary" size="sm"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton>
          </UiEmptyState>
        </template>
      </UiTable>
    </section>
  </div>
</template>
