<script setup lang="ts">
import { toggleLine, type CatalogProduct, type FormLine } from '../utils/orderForm'
import { useProductPictures } from '../../products/composables/useProductPictures'

/** Looking for a product takes the order form's place (#112), so the thumb has the whole screen. */
const lines = defineModel<FormLine[]>('lines', { required: true })
defineProps<{ money: (minor: number) => string; canAdd?: boolean }>()
defineEmits<{ done: []; byHand: [] }>()
const { t, locale } = useI18n()
const q = ref('')
const found = ref<CatalogProduct[]>([])
const next = ref<string | null>(null)
const loading = ref(true)
const failed = ref<ApiError | null>(null)
/** What the list on the screen answers. */
const searched = ref('')
let turn = 0
async function load(cursor?: string) {
  const mine = ++turn
  const text = q.value.trim()
  loading.value = true
  failed.value = null
  try {
    const res = await call(useApi().GET('/catalog/products', { params: { ...inWorkspace(), query: { status: 'active', per_page: 20, ...(text ? { q: text } : {}), ...(cursor ? { cursor } : {}) } } }))
    if (mine !== turn) return
    found.value = cursor ? [...found.value, ...(res.data ?? [])] : res.data ?? []
    next.value = res.meta?.next_cursor ?? null
    searched.value = text
  } catch (e) {
    if (mine === turn) failed.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === turn) loading.value = false
  }
}
onMounted(() => load())
onBeforeUnmount(() => turn++)
const pictures = useProductPictures(() => found.value.map((p) => p.id))
const chosen = computed(() => lines.value.filter((l) => l.product_id))
const sum = computed(() => lines.value.reduce((n, l) => n + (l.price ?? 0) * l.quantity, 0))
const title = computed(() => {
  const n = found.value.length
  if (!searched.value) return t('inbox.orderForm.newest')
  return next.value ? t('inbox.orderForm.foundMany', { q: searched.value }) : t('inbox.orderForm.found', { n: formatNumber(n, locale.value), q: searched.value }, n)
})
</script>

<template>
  <div class="flex flex-1 flex-col">
    <div class="flex flex-1 flex-col gap-2.5 p-3" data-order-results>
      <UiSearchField v-model="q" :label="t('create.pickSearch')" :placeholder="t('create.pickSearch')" :debounce="300" @search="load()" />
      <UiErrorState v-if="failed" compact :message="t('create.pickFailed')" :request-id="failed.problem.requestId" @retry="load()" />
      <UiSkeletonRows v-else-if="loading && !found.length" shape="list" :rows="4" />
      <UiEmptyState v-else-if="!found.length" compact icon="box" :title="t('create.pickNone')" />
      <template v-else>
        <p class="px-0.5 text-caption text-muted" role="status">{{ title }}</p>
        <ul class="space-y-2.5" :aria-busy="loading" :class="loading ? 'opacity-70' : ''">
          <ChatOrderPick v-for="p in found" :key="p.id" :product="p" :picture="pictures[p.id]" :money="money" :lines="lines" @toggle="lines = toggleLine(lines, $event)" />
        </ul>
        <UiPagination v-if="next" :loaded="found.length" has-more :loading="loading" @load-more="load(next!)" />
      </template>
      <button type="button" class="flex min-h-11 items-center gap-2 self-start px-1 text-start font-medium text-indigo" @click="$emit('byHand')"><UiIcon name="edit" :size="16" />{{ t('inbox.orderForm.byHand') }}</button>
    </div>
    <footer class="sticky bottom-0 shrink-0 border-t border-line bg-surface px-3 py-2.5">
      <UiButton block size="lg" @click="$emit('done')"><template v-if="chosen.length">{{ t('inbox.orderForm.done', { n: formatNumber(chosen.length, locale) }, chosen.length) }} · <bdi>{{ money(sum) }}</bdi></template><template v-else>{{ t('inbox.orderForm.backToOrder') }}</template></UiButton>
    </footer>
  </div>
</template>
