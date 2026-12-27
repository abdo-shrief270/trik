<script setup lang="ts">
import type { SideItem } from '../../ui/components/UiSideGroup.vue'
import type { TableColumn } from '../../ui/components/UiTable.vue'
import { statusChip, variantNames, type Product, type ProductStatus, type StockAlert } from '../utils/products'

/**
 * Products and back-in-stock (W17; #119, #199, #213): the catalogue, synced from the stores or added in Trik, its stock, its
 * collections, and the customers waiting for something to come back. Filters live in the URL; `?alerts=waiting` lists
 * the alerts instead.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const phone = useMediaQuery('(max-width: 47.99rem)', false)
useHead({ title: () => `${t('products.title')} · ${t('brand.name')}` })

const allowed = computed(() => can('commerce.catalog.view'))
const mayManage = computed(() => can('commerce.catalog.manage') && !session.suspended)
const mayAlerts = computed(() => can('selling.carts.manage'))
const num = (n: number) => formatNumber(n, locale.value)
const text = (v: unknown) => (typeof v === 'string' && v ? v : undefined)
const setQuery = (q: Record<string, string | undefined>) => router.replace({ query: { ...route.query, ...q } })
const oneOf = <T extends string>(list: readonly T[], v: unknown): T | null => (list as readonly unknown[]).includes(v) ? (v as T) : null

const STATUSES: readonly ProductStatus[] = ['active', 'draft', 'archived']
const ALERTS: readonly StockAlert['status'][] = ['waiting', 'notified', 'expired', 'cancelled']
const status = computed(() => oneOf(STATUSES, route.query.status))
const stock = computed(() => oneOf(['in', 'out'] as const, route.query.stock))
const source = computed(() => oneOf(['store', 'builtin'] as const, route.query.source))
const collection = computed(() => text(route.query.collection))
const alerts = computed(() => (mayAlerts.value ? oneOf(ALERTS, route.query.alerts) : null))
const typed = ref(text(route.query.q)?.slice(0, 100) ?? '')
const q = computed(() => text(route.query.q)?.slice(0, 100))
const filtered = computed(() => !!(status.value || stock.value || source.value || collection.value || q.value))
function clear() {
  typed.value = ''
  void setQuery({ status: undefined, stock: undefined, source: undefined, collection: undefined, q: undefined })
}

const list = useCursorPages<Product>(async (cursor) => {
  const res = await call(useApi().GET('/catalog/products', { params: { ...inWorkspace(), query: {
    per_page: 50, ...(q.value ? { q: q.value } : {}), ...(status.value ? { status: status.value } : {}), ...(source.value ? { source: source.value } : {}),
    ...(stock.value ? { in_stock: stock.value === 'in' } : {}), ...(collection.value ? { collection_id: collection.value } : {}), ...(cursor ? { cursor } : {}),
  } } }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}, () => JSON.stringify([q.value, status.value, source.value, stock.value, collection.value, !!alerts.value, session.workspaceId, allowed.value]), () => allowed.value && !alerts.value, ['catalog'])
const { rows, loading, error } = list
const waitingRows = useDelayedLoading(() => loading.value)
const { collections, reload: reloadCollections } = useCollections(() => allowed.value)
const waiting = useWaiting(() => mayAlerts.value)
const told = useAlerts(() => (alerts.value ? { status: alerts.value } : null), 10, () => [])

const sideOpen = ref(false)
const asideOpen = ref(false)
const picked = ref<Product | null>(null)
function show(p: Product) {
  if (phone.value && picked.value?.id === p.id) return void (picked.value = null)
  picked.value = p
  asideOpen.value = true
}
watch(alerts, () => (picked.value = null))
watch(() => session.workspaceId, () => { picked.value = null; asideOpen.value = dialog.value = collecting.value = false })
function changed(p: Product) {
  list.replace(p)
  if (picked.value?.id === p.id) picked.value = p
}
const dialog = ref(false)
const editing = ref<Product | null>(null)
function edit(p: Product | null) { editing.value = p; dialog.value = true }
function saved(p: Product, isNew: boolean) {
  if (!isNew) return changed(p)
  void list.reload(true)
  show(p)
}
function removed(p: Product) {
  list.remove(p.id)
  if (picked.value?.id === p.id) picked.value = null
  void reloadCollections()
}
const collecting = ref(false)
async function collectionsChanged() {
  await reloadCollections()
  if (!collection.value) return
  // the one being looked at may be the one that was removed
  if (collections.value.some((c) => c.id === collection.value)) void list.reload()
  else void setQuery({ collection: undefined })
}
const startCollection = ref<string | null>(null)
function openCollections(start: string | null = null) { startCollection.value = start; collecting.value = true }
async function cancelAlert(a: StockAlert) { if (await told.cancel(a)) void waiting.reload() }

const productItems = computed<SideItem[]>(() => [
  { key: 'all', label: t('products.all'), icon: 'box', active: !alerts.value && !status.value && !stock.value },
  { key: 'out', label: t('products.stock.out'), icon: 'x', active: !alerts.value && stock.value === 'out' },
  { key: 'draft', label: t('products.drafts'), icon: 'edit', active: !alerts.value && status.value === 'draft' },
  { key: 'archived', label: t('products.status.archived'), icon: 'ban', active: !alerts.value && status.value === 'archived' },
])
function choose(key: string) {
  void setQuery({ alerts: undefined, stock: key === 'out' ? 'out' : undefined, status: key === 'draft' || key === 'archived' ? key : undefined })
}
const alertItems = computed<SideItem[]>(() => [
  { key: 'waiting', label: t('products.alerts.waiting'), icon: 'bell', count: waiting.total.value, active: alerts.value === 'waiting' },
  { key: 'notified', label: t('products.alerts.status.notified'), icon: 'check', active: alerts.value === 'notified' },
  { key: 'expired', label: t('products.alerts.status.expired'), icon: 'clock', active: alerts.value === 'expired' },
  { key: 'cancelled', label: t('products.alerts.status.cancelled'), icon: 'x', active: alerts.value === 'cancelled' },
])
const collectionItems = computed<SideItem[]>(() => collections.value.map((c) => ({ key: c.id, label: c.name, count: c.product_ids.length, active: !alerts.value && collection.value === c.id })))
const sourceModel = computed({ get: () => source.value as string | null, set: (v) => void setQuery({ alerts: undefined, source: v ?? undefined }) })
const columns = computed<TableColumn[]>(() => [
  { id: 'product', label: t('products.col.product'), primary: true },
  { id: 'source', label: t('products.col.source') },
  // with a product open its variants are in the panel, and the table needs the room
  ...(picked.value && !phone.value ? [] : [{ id: 'variants', label: t('products.variants') }]),
  { id: 'price', label: t('products.form.price'), numeric: true, class: 'whitespace-nowrap' },
  { id: 'stock', label: t('products.stock.title'), class: 'whitespace-nowrap' },
  ...(waiting.counts.value ? [{ id: 'alerts', label: t('products.alerts.title'), class: 'whitespace-nowrap' }] : []),
  { id: 'status', label: t('products.form.status') },
])
const names = (p: Product) => { const v = variantNames(p.variants); return v.shown.length ? `${v.shown.join(t('customers.listJoin'))}${v.more ? ` +${num(v.more)}` : ''}` : '—' }
const anyStore = computed(() => rows.value.some((p) => p.source === 'store'))
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" v-model:aside-open="asideOpen" :side-label="t('products.menu')" :aside-label="t('products.details')">
    <template #side>
      <nav :aria-label="t('products.title')">
        <UiSideGroup :title="t('products.title')" :items="productItems" collapsible @select="choose" />
        <UiSideGroup v-if="mayAlerts" :title="t('products.alerts.title')" :items="alertItems" collapsible @select="(k) => setQuery({ alerts: k })" />
        <SideChoices v-model="sourceModel" :title="t('products.col.source')" :options="[{ value: 'store', label: t('products.source.store') }, { value: 'builtin', label: t('products.source.builtin') }]" />
        <UiSideGroup v-if="collections.length || mayManage" class="mt-3.5" :title="t('products.collections.title')" :items="collectionItems" collapsible @select="(k) => setQuery({ alerts: undefined, collection: collection === k ? undefined : k })">
          <template v-if="mayManage" #action><UiButton icon="plus" size="sm" variant="ghost" :label="t('products.collections.new')" @click="openCollections('new')" /></template>
        </UiSideGroup>
      </nav>
    </template>
    <template #topbar>
      <h1 class="font-display text-h1 font-bold tracking-[-0.01em]">{{ t('products.title') }}</h1>
      <span v-if="waiting.total.value" class="text-caption text-muted max-md:hidden">{{ t(`products.alerts.waitingAll.${pluralForm(waiting.total.value, locale)}`, { n: num(waiting.total.value) }) }}</span>
      <div class="ms-auto flex items-center gap-2">
        <UiButton v-if="allowed" size="sm" variant="secondary" :aria-label="t('products.collections.title')" data-collections @click="openCollections()"><UiIcon name="orders" :size="14" /><span class="max-md:hidden">{{ t('products.collections.title') }}</span></UiButton>
        <UiButton v-if="mayManage" size="sm" :aria-label="t('products.add')" data-add-product @click="edit(null)"><UiIcon name="plus" :size="14" /><span class="max-md:hidden">{{ t('products.add') }}</span></UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !allowed" kind="permission" centered class="m-auto" :title="t('products.denied')" :body="t('crm.denied')" />

    <UiProblemState v-else-if="session.suspended" kind="suspended" centered class="m-auto" />
    <!-- the back-in-stock alerts -->
    <div v-else-if="alerts" class="flex flex-col gap-3 px-gutter py-4 [&>*]:shrink-0">
      <h2 class="text-h2 font-semibold">{{ t(`products.alerts.list.${alerts}`) }}</h2>
      <p class="text-muted">{{ t('products.alerts.hint') }}</p>
      <UiSkeletonRows v-if="told.loading.value" shape="list" :rows="6" />
      <UiErrorState v-else-if="told.error.value" :message="t(problemMessageKey(told.error.value.problem))" :request-id="told.error.value.problem.requestId" support-to="/support" @retry="told.reload()" />
      <UiEmptyState v-else-if="!told.rows.value.length" icon="bell" :title="t('products.alerts.noneTitle')" :body="t('products.alerts.noneBody')" />
      <template v-else>
        <ul class="divide-y divide-line-soft rounded-card border border-line px-3.5"><AlertRow v-for="a in told.rows.value" :key="a.id" show-product :alert="a" :customer="told.personOf(a)" :product="told.productOf(a)" :busy="told.busy.value === a.id" @cancel="cancelAlert(a)" /></ul>
        <UiPagination :loaded="told.rows.value.length" :has-more="told.hasMore.value" :loading="told.loadingMore.value" @load-more="told.more" />
      </template>
    </div>

    <div v-else class="flex flex-col gap-3 py-3 md:px-gutter [&>*]:shrink-0">
      <div class="flex flex-wrap items-center gap-2 max-md:px-gutter">
        <UiSearchField v-model="typed" class="w-full md:w-72" :label="t('products.search')" :placeholder="t('products.search')" :debounce="350" @search="setQuery({ q: $event.trim() || undefined })" />
        <UiMenu :label="t('products.form.status')" width="w-48">
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="t('products.form.status')" :value="t(status ? `products.status.${status}` : 'products.any')" :active="!!status" v-bind="attrs" @click="toggle" @clear="setQuery({ status: undefined })" /></template>
          <template #default="{ close }"><UiMenuItem :checked="!status" @click="close(); setQuery({ status: undefined })">{{ t('products.any') }}</UiMenuItem><UiMenuItem v-for="s in STATUSES" :key="s" :checked="status === s" @click="close(); setQuery({ status: s })">{{ t(`products.status.${s}`) }}</UiMenuItem></template>
        </UiMenu>
        <UiMenu v-if="collections.length" :label="t('products.collections.one')">
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="t('products.collections.one')" :value="collections.find((c) => c.id === collection)?.name" :active="!!collection" v-bind="attrs" @click="toggle" @clear="setQuery({ collection: undefined })" /></template>
          <template #default="{ close }"><div class="relative max-h-72 overflow-y-auto"><UiMenuItem v-for="c in collections" :key="c.id" :checked="collection === c.id" @click="close(); setQuery({ collection: c.id })"><bdi>{{ c.name }}</bdi></UiMenuItem></div></template>
        </UiMenu>
        <UiMenu :label="t('products.stock.title')" width="w-48">
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="t('products.stock.title')" :value="t(stock ? `products.stock.${stock}` : 'products.any')" :active="!!stock" v-bind="attrs" @click="toggle" @clear="setQuery({ stock: undefined })" /></template>
          <template #default="{ close }"><UiMenuItem :checked="!stock" @click="close(); setQuery({ stock: undefined })">{{ t('products.any') }}</UiMenuItem><UiMenuItem v-for="s in (['in', 'out'] as const)" :key="s" :checked="stock === s" @click="close(); setQuery({ stock: s })">{{ t(`products.stock.${s}`) }}</UiMenuItem></template>
        </UiMenu>
        <UiFilterChip v-if="source" :label="t(`products.source.${source}`)" active clearable @click="setQuery({ source: undefined })" @clear="setQuery({ source: undefined })" />
        <UiButton v-if="filtered" size="sm" variant="ghost" @click="clear">{{ t('ui.filters.clear') }}</UiButton>
        <p v-if="anyStore" class="ms-auto inline-flex items-center gap-1 text-caption text-muted max-md:ms-0"><UiIcon name="lock" :size="13" />{{ t('products.readOnly') }}</p>
      </div>

      <template v-if="phone && rows.length">
        <ProductCards :rows="rows" :current="picked?.id ?? null" :counts="waiting.counts.value" @pick="show">
          <template #default="{ product }"><ProductDetails :product="product" :counts="waiting.counts.value" :may-manage="mayManage" @changed="changed" @edit="edit(product)" @removed="removed" @alerts="waiting.reload" /></template>
        </ProductCards>
        <UiPagination class="px-gutter" :loaded="rows.length" :has-more="list.hasMore.value" :loading="list.loadingMore.value" @load-more="list.more" />
      </template>
      <UiTable
        v-else class="mx-4 sm:mx-5 md:mx-0" :caption="t('products.title')" :columns="columns" :rows="rows" stack :stack-below="700" clickable :current="picked?.id ?? null"
        :loading="waitingRows || loading" :error="!!error" :skeleton-rows="8" :loaded="rows.length" :has-more="list.hasMore.value" :loading-more="list.loadingMore.value" @row-click="show" @load-more="list.more"
      >
        <template #cell-product="{ row: p }">
          <span class="flex min-w-0 items-center gap-2.5"><ProductPicture /><span class="min-w-0"><button type="button" class="relative block max-w-52 truncate text-start font-medium hit-44 hover:underline" @click="show(p)"><bdi>{{ p.title }}</bdi></button><span class="block text-caption font-normal text-muted"><bdi v-if="p.sku" dir="ltr">{{ p.sku }}</bdi><template v-if="p.sku && p.variants.length"> · </template><template v-if="p.variants.length">{{ t(`products.variantsN.${pluralForm(p.variants.length, locale)}`, { n: num(p.variants.length) }) }}</template></span></span></span>
        </template>
        <template #cell-source="{ row: p }"><UiChip :tone="p.source === 'store' ? 'mute' : 'out'">{{ t(`products.sourceShort.${p.source}`) }}</UiChip></template>
        <template #cell-variants="{ row: p }"><span class="line-clamp-2 max-w-40" :class="p.variants.length ? '' : 'text-muted'"><bdi>{{ names(p) }}</bdi></span></template>
        <template #cell-price="{ row: p }"><bdi>{{ p.price === null ? '—' : formatMoney({ amount: p.price, currency: p.currency }, locale) }}</bdi></template>
        <template #cell-stock="{ row: p }"><StockChip :stock="p.stock" /></template>
        <template #cell-alerts="{ row: p }"><span v-if="waiting.counts.value?.get(p.id)" class="font-medium text-indigo">{{ t(`products.alerts.waitingN.${pluralForm(waiting.counts.value.get(p.id)!, locale)}`, { n: num(waiting.counts.value.get(p.id)!) }) }}</span><span v-else class="text-muted">—</span></template>
        <template #cell-status="{ row: p }"><UiChip :tone="statusChip(p.status)">{{ t(`products.status.${p.status}`) }}</UiChip></template>
        <template #error><UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" support-to="/support" @retry="list.reload()" /></template>
        <template #empty>
          <UiEmptyState v-if="filtered" variant="filtered" :title="t('products.empty.filtered')" :body="t('products.empty.filteredBody')"><UiButton size="sm" variant="secondary" @click="clear">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState>
          <UiEmptyState v-else variant="first-run" icon="box" :title="t('products.empty.title')" :body="t('products.empty.body')"><UiButton v-if="mayManage" size="sm" @click="edit(null)"><UiIcon name="plus" :size="14" />{{ t('products.add') }}</UiButton></UiEmptyState>
        </template>
      </UiTable>
    </div>

    <ProductDialog v-if="mayManage" v-model="dialog" :product="editing" @saved="saved" />
    <CollectionsDialog v-model="collecting" :collections="collections" :may-manage="mayManage" :start="startCollection" @changed="collectionsChanged" />

    <template v-if="picked && !phone && !alerts" #aside>
      <UiEndPanel :title="picked.title" @close="picked = null">
        <template #avatar><ProductPicture size="lg" /></template>
        <template #subtitle><span class="inline-flex items-center gap-1.5"><bdi>{{ picked.price === null ? '—' : formatMoney({ amount: picked.price, currency: picked.currency }, locale) }}</bdi> · {{ t(`products.sourceShort.${picked.source}`) }} <UiChip :tone="statusChip(picked.status)">{{ t(`products.status.${picked.status}`) }}</UiChip></span></template>
        <ProductDetails :product="picked" :counts="waiting.counts.value" :may-manage="mayManage" @changed="changed" @edit="edit(picked)" @removed="removed" @alerts="waiting.reload" />
      </UiEndPanel>
    </template>
  </UiFrame>
</template>
