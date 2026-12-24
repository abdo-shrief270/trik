<script setup lang="ts">
import type { components } from '~/types/api'
import { productsInList } from '../utils/inbox'

/**
 * Products in a chat (#66, #213; features `chat_commerce` and `interactive_messages`): search the catalogue, tick one or
 * more, send. One goes as a card, several as a list, a collection as its own list. The API decides how WhatsApp shows them
 * (a catalogue card, "Add to cart" or a link) and refuses what cannot be sold; nothing goes out before Send. A list leaves
 * out what has no price or is out of stock, and one without a Meta catalogue (`catalogue`) holds ten: said before and after.
 */
type Product = components['schemas']['CatalogProduct']
type Collection = components['schemas']['CatalogCollection']
const MAX = 10
/** The words over a list, in the customer's language (WhatsApp needs some): sent to them, not shown here, so not an i18n key. */
const LIST_BODY = { ar: 'اختار اللي يعجبك من منتجاتنا 👇', en: 'Pick what you like from our products 👇' } as const
const props = defineProps<{ conversationId: string; language: string; /** The number has a Meta catalogue: WhatsApp shows its prices, and a list holds more than ten. */ catalogue?: boolean }>()
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ windowClosed: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()

const q = ref('')
const products = ref<Product[]>([])
const collections = ref<Collection[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref<ApiError | null>(null)
const problem = ref('')
const picked = ref<string[]>([])
const unpriced = new Set<string>() // also for the ticked ones another search no longer shows
let turn = 0
async function load(cursor?: string) {
  const mine = ++turn
  loading.value = true
  failed.value = null
  try {
    const search = q.value.trim()
    const res = await call(useApi().GET('/catalog/products', { params: { ...inWorkspace(), query: { status: 'active', in_stock: true, per_page: 20, ...(search ? { q: search } : {}), ...(cursor ? { cursor } : {}) } } }))
    if (mine !== turn) return
    products.value = cursor ? [...products.value, ...res.data] : res.data
    for (const p of res.data) if (p.price === null) unpriced.add(p.id)
    next.value = res.meta?.next_cursor ?? null
  } catch (e) {
    if (mine === turn) failed.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === turn) loading.value = false
  }
}
async function loadCollections() {
  collections.value = await call(useApi().GET('/catalog/collections', { params: { ...inWorkspace(), query: { per_page: 20 } } })).then((r) => r.data.filter((c) => c.product_ids.length), () => [])
}
watch([open, () => props.conversationId], ([on]) => {
  if (!on) return
  q.value = problem.value = ''
  picked.value = []
  products.value = []
  void load()
  void loadCollections()
}, { immediate: true })
const toggle = (id: string) => { picked.value = picked.value.includes(id) ? picked.value.filter((x) => x !== id) : [...picked.value, id].slice(0, MAX) }
const price = (p: Product) => (p.price === null ? t('inbox.products.noPrice') : formatMoney({ amount: p.price, currency: p.currency }, locale.value))

const num = (n: number) => formatNumber(n, locale.value)
/** Some of the ticked products will not be in the list. One alone goes as a card, with or without a price. */
const leavesOut = computed(() => !props.catalogue && picked.value.length > 1 && picked.value.some((id) => unpriced.has(id)))
const cut = (c: Collection) => !props.catalogue && c.product_ids.length > MAX

const words = computed(() => (props.language === 'en' ? 'en' as const : 'ar' as const))
type Pick = { products: string[] } | { collection: string }
const sending = useAttempt((key: string, conversation: string, what: Pick) => call(useApi().POST('/inbox/conversations/{conversation}/messages', {
  params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { conversation } },
  body: {
    language: words.value,
    ...('collection' in what ? { type: 'products', body: LIST_BODY[words.value], products: { collection_id: what.collection } }
      : what.products.length === 1 ? { type: 'product', product: { product_id: what.products[0]! } }
        : { type: 'products', body: LIST_BODY[words.value], products: { product_ids: what.products } }),
  },
})))
async function send(what: Pick) {
  problem.value = ''
  try {
    const res = await sending.run(props.conversationId, what)
    if (!res) return
    const total = 'collection' in what ? collections.value.find((c) => c.id === what.collection)?.product_ids.length ?? 0 : what.products.length
    const n = productsInList(res.data?.content)
    if (n !== null && n < total) toast.info(t('inbox.products.sentSome', { n: num(n), total: num(total), max: num(MAX) }), { duration: 10_000 })
    else toast.success(t('inbox.products.sent'))
    open.value = false
  } catch (e) {
    const refused = e instanceof ApiError ? e.code : ''
    const code = refused === 'out-of-stock' && ('collection' in what || what.products.length > 1) ? 'none-to-send' : refused
    problem.value = te(`inbox.products.errors.${code}`) ? t(`inbox.products.errors.${code}`) : te(`inbox.errors.${code}`) ? t(`inbox.errors.${code}`) : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
    if (code === 'window-closed') emit('windowClosed')
  }
}
</script>

<template>
  <UiSheet v-model="open" :title="t('inbox.products.title')" desktop="modal">
    <div data-chat-products>
      <UiAlert v-if="problem" tone="danger" live="assertive" class="mb-3">{{ problem }}</UiAlert>
      <UiSearchField v-model="q" :label="t('create.pickSearch')" :placeholder="t('create.pickSearch')" :debounce="300" @search="load()" />
      <ul v-if="collections.length && !q.trim()" class="mt-3 divide-y divide-line-soft" :aria-label="t('products.collections.title')">
        <li v-for="c in collections" :key="c.id" class="flex items-center gap-3 py-2">
          <span class="min-w-0 flex-1"><bdi class="block truncate font-medium">{{ c.name }}</bdi><span class="text-caption text-muted">{{ t('inbox.products.collection', { n: num(c.product_ids.length) }) }}<template v-if="cut(c)"> · {{ t('inbox.products.firstTen', { max: num(MAX) }) }}</template></span></span>
          <UiButton size="sm" variant="secondary" :disabled="sending.busy.value" :aria-label="t('inbox.products.sendOne', { name: c.name })" @click="send({ collection: c.id })">{{ t('inbox.send') }}</UiButton>
        </li>
      </ul>
      <UiSkeletonRows v-if="loading && !products.length" shape="list" :rows="4" class="mt-3" />
      <UiErrorState v-else-if="failed && !products.length" compact class="mt-3" :message="t('create.pickFailed')" :request-id="failed.problem.requestId" @retry="load()" />
      <UiEmptyState v-else-if="!products.length" compact class="mt-3" icon="box" :title="t('create.pickNone')" />
      <ul v-else class="mt-1 divide-y divide-line-soft" :aria-label="t('products.collections.products')">
        <li v-for="p in products" :key="p.id" class="flex min-h-11 items-center gap-3 py-2">
          <UiCheckbox :model-value="picked.includes(p.id)" :label="p.title" :disabled="!picked.includes(p.id) && picked.length >= MAX" class="min-w-0 flex-1" @update:model-value="toggle(p.id)" />
          <bdi class="shrink-0 text-caption text-muted tabular-nums">{{ price(p) }}</bdi>
        </li>
      </ul>
      <UiPagination v-if="next" class="mt-2" :loaded="products.length" has-more :loading="loading" @load-more="load(next!)" />
    </div>
    <template #footer>
      <p v-if="leavesOut" class="me-auto min-w-0 flex-1 text-caption text-warning max-md:basis-full" role="status" data-left-out>{{ t('inbox.products.noPriceNote') }}</p>
      <UiButton variant="secondary" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton class="max-md:flex-1" :disabled="!picked.length" :loading="sending.busy.value" data-send-products @click="send({ products: picked })"><UiIcon name="send" :size="16" />{{ picked.length > 1 ? t('inbox.products.sendMany', { n: formatNumber(picked.length, locale) }) : t('inbox.send') }}</UiButton>
    </template>
  </UiSheet>
</template>
