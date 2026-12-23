<script setup lang="ts">
import type { components } from '~/types/api'
import { pickedItem, type DraftItem } from '../utils/orders'

/** Pick an item from the catalogue (#119): search, then a product or one of its sizes. The dialog stays open for the next one. */
type Product = components['schemas']['CatalogProduct']
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ pick: [DraftItem] }>()
const { t, locale } = useI18n()
const q = ref('')
const found = ref<Product[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref<ApiError | null>(null)
let turn = 0
async function load(cursor?: string) {
  const mine = ++turn
  loading.value = true
  failed.value = null
  try {
    const res = await call(useApi().GET('/catalog/products', { params: { ...inWorkspace(), query: { status: 'active', per_page: 20, ...(q.value.trim() ? { q: q.value.trim() } : {}), ...(cursor ? { cursor } : {}) } } }))
    if (mine !== turn) return
    found.value = cursor ? [...found.value, ...(res.data ?? [])] : res.data ?? []
    next.value = res.meta?.next_cursor ?? null
  } catch (e) {
    if (mine === turn) failed.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === turn) loading.value = false
  }
}
watch(open, (on) => { if (on) { q.value = ''; found.value = []; void load() } })
const price = (p: Product, v?: Product['variants'][number]) => { const amount = v?.price ?? p.price; return amount === null ? '' : formatMoney({ amount, currency: p.currency }, locale.value) }
const stock = (n: number | null, inStock: boolean) => (n === null ? t(inStock ? 'create.stockIn' : 'create.stockOut') : n > 0 ? t('create.stock', { n: formatNumber(n, locale.value) }) : t('create.stockOut'))
</script>

<template>
  <UiSheet v-model="open" :title="t('create.pickTitle')" desktop="modal">
    <UiSearchField v-model="q" :label="t('create.pickSearch')" :placeholder="t('create.pickSearch')" :debounce="300" @search="load()" />
    <UiSkeletonRows v-if="loading && !found.length" shape="list" :rows="4" class="mt-3" />
    <UiErrorState v-else-if="failed && !found.length" compact class="mt-3" :message="t('create.pickFailed')" :request-id="failed.problem.requestId" @retry="load()" />
    <UiEmptyState v-else-if="!found.length" compact class="mt-3" icon="box" :title="t('create.pickNone')" />
    <ul v-else class="mt-3 divide-y divide-line-soft">
      <li v-for="p in found" :key="p.id" class="py-2.5">
        <div class="flex items-center gap-3">
          <span class="min-w-0 flex-1"><span class="block truncate font-medium"><bdi>{{ p.title }}</bdi></span><span class="block text-caption text-muted"><bdi>{{ [price(p), stock(p.stock, p.in_stock)].filter(Boolean).join(' · ') }}</bdi></span></span>
          <UiButton v-if="!p.variants.length" size="sm" variant="secondary" icon="plus" :label="t('create.pickAdd', { name: p.title })" @click="emit('pick', pickedItem(p))" />
        </div>
        <div v-if="p.variants.length" class="mt-2 flex flex-wrap gap-1.5">
          <UiButton v-for="v in p.variants" :key="v.id" size="sm" variant="secondary" :aria-label="t('create.pickAdd', { name: `${p.title} ${v.title}` })" @click="emit('pick', pickedItem(p, v))"><bdi>{{ v.title }}</bdi><span v-if="v.stock !== null" class="font-normal" :class="v.stock > 0 ? 'text-muted' : 'text-danger'">{{ formatNumber(v.stock, locale) }}</span></UiButton>
        </div>
      </li>
    </ul>
    <UiPagination v-if="next" class="mt-2" :loaded="found.length" has-more :loading="loading" @load-more="load(next!)" />
  </UiSheet>
</template>
