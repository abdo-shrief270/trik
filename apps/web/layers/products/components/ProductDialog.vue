<script setup lang="ts">
import { idempotencyKeeper } from '../../inbox/utils/templates'
import { VARIANTS_MAX, productBody, productForm, productPatch, productProblems, type Product } from '../utils/products'

/** Add a product, or change one added in Trik (#119): price, stock, variants. A store's products are changed in the store. */
const props = defineProps<{ product: Product | null }>()
const emit = defineEmits<{ saved: [Product, isNew: boolean] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()
const { currency, currencyKnown } = useWorkspaceSettings()
const explain = useProductError()
const keys = idempotencyKeeper()
const id = useId()
const form = ref(productForm(null))
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
let made = 0
const addVariant = () => form.value.variants.push({ key: `new-${++made}`, id: null, title: '', sku: '', price: '', stock: '' })
watch(open, (v) => {
  if (!v) return
  form.value = productForm(props.product)
  attempted.value = false
  failure.value = ''
}, { immediate: true })
const money = computed(() => props.product?.currency ?? currency.value)
const mayPrice = computed(() => !!props.product || currencyKnown.value)
const problems = computed(() => (attempted.value ? productProblems(form.value, money.value) : {}))
const say = (field: string) => (problems.value[field] ? t(`products.problem.${problems.value[field]}`) : undefined)
const statuses = computed(() => (['active', 'draft', 'archived'] as const).map((value) => ({ value, label: t(`products.status.${value}`) })))
const status = computed({ get: () => form.value.status as string, set: (v) => (form.value.status = v as Product['status']) })
async function save() {
  attempted.value = true
  failure.value = ''
  await nextTick()
  if (saving.value || !mayPrice.value) return
  if (Object.keys(productProblems(form.value, money.value)).length) return void focusFirstInvalid(document.getElementById(id) ?? document)
  const p = props.product
  const body = { ...productBody(form.value, money.value), currency: money.value }
  saving.value = true
  try {
    let patch: ReturnType<typeof productPatch> | null = null
    if (p) {
      // the variants go as one list, stock included: read them again, so an order that came in since keeps its pieces
      const params = { ...inWorkspace(), path: { product: p.id } }
      patch = productPatch(p, form.value)
      if (patch.variants) patch = productPatch(p, form.value, (await call(useApi().GET('/catalog/products/{product}', { params }))).data)
      if (!Object.keys(patch).length) return void (open.value = false)
    }
    const data = p && patch
      ? (await call(useApi().PATCH('/catalog/products/{product}', { params: { ...inWorkspace(), path: { product: p.id } }, body: { ...patch, currency: p.currency } }))).data
      : (await call(useApi().POST('/catalog/products', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor(body) } }, body }))).data
    keys.reset()
    open.value = false
    toast.success(t(p ? 'products.saved' : 'products.added'))
    emit('saved', data, !p)
  } catch (e) {
    failure.value = explain(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" size="lg" :title="t(product ? 'products.editTitle' : 'products.add')" :dismissible="!saving">
    <form :id="id" class="space-y-4" novalidate @submit.prevent="save">
      <CurrencyNotice v-if="!mayPrice" />
      <UiInput v-model="form.title" required :label="t('products.form.title')" :error="say('title')" dir="auto" maxlength="255" autocomplete="off" />
      <div class="grid gap-3 sm:grid-cols-3">
        <UiInput v-model="form.price" required inputmode="decimal" dir="ltr" :label="t('products.form.price')" :suffix="money" :disabled="!mayPrice" :error="say('price')" maxlength="12" autocomplete="off" />
        <UiInput v-model="form.sku" dir="ltr" :label="t('products.form.sku')" :hint="t('products.form.skuHint')" :error="say('sku')" maxlength="100" autocomplete="off" />
        <UiSelect v-model="status" :label="t('products.form.status')" :options="statuses" />
      </div>
      <UiTextarea v-model="form.description" :label="t('products.form.description')" :rows="3" :maxlength="2000" :error="say('description')" dir="auto" />
      <div class="grid gap-3 sm:grid-cols-2">
        <UiInput v-if="!form.variants.length" v-model="form.stock" inputmode="numeric" dir="ltr" :label="t('products.stock.title')" :hint="t('products.form.stockHint')" :error="say('stock')" maxlength="7" autocomplete="off" />
        <UiInput v-model="form.weight" inputmode="numeric" dir="ltr" :label="t('products.form.weight')" :suffix="t('products.form.grams')" :hint="t('products.form.weightHint')" :error="say('weight')" maxlength="7" autocomplete="off" />
      </div>
      <UiInput v-model="form.image" type="url" inputmode="url" dir="ltr" :label="t('products.form.image')" :hint="t('products.form.imageHint')" :error="say('image')" maxlength="2000" autocomplete="off" />
      <UiInput v-model="form.url" type="url" inputmode="url" dir="ltr" :label="t('products.form.url')" :error="say('url')" maxlength="2000" autocomplete="off" />

      <section class="rounded-card border border-line p-3">
        <h3 class="font-semibold">{{ t('products.variants') }}</h3>
        <p class="text-caption text-muted">{{ t('products.form.variantsHint') }}</p>
        <ul v-if="form.variants.length" class="mt-2.5 space-y-3">
          <li v-for="(v, i) in form.variants" :key="v.key" class="grid grid-cols-2 items-start gap-2 border-t border-line-soft pt-2.5 sm:grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_minmax(0,1.2fr)_minmax(0,1fr)_auto]" role="group" :aria-label="t('products.form.variantN', { n: i + 1 })">
            <UiInput v-model="v.title" :label="t('products.form.variantName')" :placeholder="t('products.form.variantHint')" :error="say(`variant:${v.key}:title`)" dir="auto" maxlength="100" autocomplete="off" />
            <UiInput v-model="v.sku" dir="ltr" :label="t('products.form.sku')" :error="say(`variant:${v.key}:sku`)" maxlength="100" autocomplete="off" />
            <UiInput v-model="v.price" inputmode="decimal" dir="ltr" :label="t('products.form.price')" :placeholder="form.price" :disabled="!mayPrice" :error="say(`variant:${v.key}:price`)" maxlength="12" autocomplete="off" />
            <UiInput v-model="v.stock" inputmode="numeric" dir="ltr" :label="t('products.stock.title')" placeholder="—" :error="say(`variant:${v.key}:stock`)" maxlength="7" autocomplete="off" />
            <UiButton class="sm:mt-6" icon="trash" variant="ghost" :label="t('products.form.removeVariant', { name: v.title || i + 1 })" @click="form.variants = form.variants.filter((x) => x.key !== v.key)" />
          </li>
        </ul>
        <UiButton class="mt-3" size="sm" variant="secondary" :disabled="form.variants.length >= VARIANTS_MAX" @click="addVariant"><UiIcon name="plus" :size="14" />{{ t('products.form.addVariant') }}</UiButton>
      </section>
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template #footer>
      <UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="id" :disabled="!mayPrice" :loading="saving">{{ t(product ? 'ui.save' : 'products.add') }}</UiButton>
    </template>
  </UiModal>
</template>
