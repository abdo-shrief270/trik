<script setup lang="ts">
import { idempotencyKeeper } from '../../inbox/utils/templates'
import { isolate } from '../../inbox/utils/bidi'
import { pageOf, stockInput, type Product, type Variant } from '../utils/products'

/**
 * A product's variants with their stock, and the customers waiting for it (W17): the end panel on a desktop, under
 * its row on a phone. A store's product is read-only here; one added in Trik has "Set stock", edit and remove.
 */
const props = defineProps<{ product: Product; counts: Map<string, number> | null; mayManage: boolean }>()
const emit = defineEmits<{ changed: [Product]; edit: []; removed: [Product]; alerts: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const explain = useProductError()
const num = (n: number) => formatNumber(n, locale.value)
const editable = computed(() => props.mayManage && props.product.editable)
const page = computed(() => pageOf(props.product))

const waiting = useAlerts(() => ({ status: 'waiting', product_id: props.product.id }), 5, () => [props.product])
async function cancel(a: Parameters<typeof waiting.cancel>[0]) { if (await waiting.cancel(a)) emit('alerts') }

// ---- stock ----
const editing = ref<string | null>(null) // a variant's id, or '' for a product without variants
const typed = ref('')
const shown = ref<number | null>(null)
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
const keys = idempotencyKeeper()
watch(() => props.product.id, () => (editing.value = null))
function edit(v: Variant | null) {
  editing.value = v?.id ?? ''
  const stock = v ? v.stock : props.product.stock
  shown.value = stock
  typed.value = stock === null ? '' : String(stock)
  attempted.value = false
  failure.value = ''
}
const problem = computed(() => (attempted.value && stockInput(typed.value) === undefined ? t('products.problem.number') : failure.value || undefined))
async function save() {
  attempted.value = true
  failure.value = ''
  const set = stockInput(typed.value)
  if (set === undefined || saving.value) return
  // not changed: sending the number that was on screen would undo an order that came in since
  if (set === shown.value) return void (editing.value = null)
  const product = props.product.id
  const body = { ...(editing.value ? { variant_id: editing.value } : {}), set }
  saving.value = true
  try {
    const data = (await call(useApi().POST('/catalog/products/{product}/stock', { params: { path: { product }, header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor([product, body]) } }, body }))).data
    keys.reset()
    // another product may be open by now, with a field of its own
    if (props.product.id === product) editing.value = null
    toast.success(t('products.stock.saved'))
    emit('changed', data)
  } catch (e) {
    if (props.product.id === product) failure.value = explain(e)
    else toast.error(explain(e))
  } finally {
    saving.value = false
  }
}
async function remove() {
  const p = props.product
  if (!(await confirm({ title: t('products.removeTitle', { product: isolate(p.title) }), body: t('products.removeBody'), confirmLabel: t('products.remove'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/catalog/products/{product}', { params: { ...inWorkspace(), path: { product: p.id } } }))
    toast.success(t('products.removed'))
    emit('removed', p)
  } catch (e) {
    toast.error(explain(e))
  }
}
const lines = computed<{ key: string; title: string; variant: Variant | null; stock: number | null; waiting: number }[]>(() => (props.product.variants.length
  ? props.product.variants.map((v) => ({ key: v.id, title: v.title, variant: v, stock: v.stock, waiting: props.counts?.get(`${props.product.id}:${v.id}`) ?? 0 }))
  : [{ key: '', title: t('products.stock.title'), variant: null, stock: props.product.stock, waiting: 0 }]))
</script>

<template>
  <div class="space-y-2.5">
    <div v-if="page || editable" class="flex flex-wrap gap-2">
      <a v-if="page" :href="page" target="_blank" rel="noopener noreferrer" class="relative inline-flex h-7 flex-1 items-center justify-center gap-1.5 rounded-control border border-outline bg-surface px-2.5 text-caption font-medium hit-44 hover:bg-surface-hover max-md:h-11"><UiIcon name="externalLink" :size="14" />{{ t(product.source === 'store' ? 'products.openStore' : 'products.openPage') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
      <template v-if="editable">
        <UiButton size="sm" variant="secondary" class="flex-1 max-md:h-11" data-edit-product @click="emit('edit')"><UiIcon name="edit" :size="14" />{{ t('products.edit') }}</UiButton>
        <UiButton size="sm" variant="secondary" icon="trash" :label="t('products.remove')" class="max-md:size-11" @click="remove" />
      </template>
    </div>

    <UiEndPanelSection :title="t(product.variants.length ? 'products.variants' : 'products.stock.title')">
      <template v-if="product.variants.length && product.stock !== null" #end>{{ t('products.stock.total', { n: num(product.stock) }) }}</template>
      <ul class="relative max-h-96 divide-y divide-line-soft overflow-y-auto">
        <li v-for="line in lines" :key="line.key" class="py-1.5">
          <div class="flex min-h-7 items-center gap-2">
            <span class="min-w-0 flex-1 truncate"><bdi>{{ line.title }}</bdi></span>
            <span v-if="line.waiting" class="shrink-0 text-caption text-indigo">{{ t(`products.alerts.waitingN.${pluralForm(line.waiting, locale)}`, { n: num(line.waiting) }) }}</span>
            <StockChip class="shrink-0" :stock="line.stock" />
            <UiButton v-if="editable && editing !== line.key" size="sm" variant="ghost" icon="edit" :label="t('products.stock.setOf', { name: line.title })" data-set-stock @click="edit(line.variant)" />
          </div>
          <form v-if="editing === line.key" class="mt-1.5 flex items-start gap-1.5" @submit.prevent="save">
            <UiInput v-model="typed" class="min-w-0 flex-1" inputmode="numeric" dir="ltr" :label="t('products.stock.setOf', { name: line.title })" hide-label :placeholder="t('products.stock.untracked')" :error="problem" maxlength="7" autocomplete="off" />
            <UiButton type="submit" :loading="saving">{{ t('ui.save') }}</UiButton>
            <UiButton icon="x" variant="ghost" :label="t('ui.cancel')" :disabled="saving" @click="editing = null" />
          </form>
        </li>
      </ul>
      <p class="mt-2 text-caption text-muted">{{ t(product.source === 'store' ? 'products.stock.fromStore' : 'products.stock.hint') }}</p>
    </UiEndPanelSection>

    <UiEndPanelSection v-if="waiting.allowed.value" :title="t('products.alerts.forThis')">
      <template v-if="counts?.get(product.id)" #end><UiChip tone="info">{{ num(counts.get(product.id)!) }}</UiChip></template>
      <p class="text-caption text-muted">{{ t('products.alerts.hint') }}</p>
      <UiSkeleton v-if="waiting.loading.value" class="mt-2 h-14 w-full" />
      <p v-else-if="waiting.error.value" class="mt-2 flex items-center justify-between gap-2 text-muted">{{ t('products.alerts.failed') }}<UiButton size="sm" variant="secondary" @click="waiting.reload()">{{ t('ui.error.retry') }}</UiButton></p>
      <p v-else-if="!waiting.rows.value.length" class="mt-2 text-muted">{{ t('products.alerts.nobody') }}</p>
      <ul v-else class="mt-1 divide-y divide-line-soft"><AlertRow v-for="a in waiting.rows.value" :key="a.id" :alert="a" :customer="waiting.personOf(a)" :product="product" :busy="waiting.busy.value === a.id" @cancel="cancel(a)" /></ul>
      <button v-if="waiting.hasMore.value" type="button" class="relative mt-1.5 text-caption font-medium text-indigo hit-44 hover:underline" :disabled="waiting.loadingMore.value" @click="waiting.more">{{ t('ui.pagination.more') }}</button>
    </UiEndPanelSection>
  </div>
</template>
