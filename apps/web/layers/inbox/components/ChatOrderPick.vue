<script setup lang="ts">
import { lineKey, lineOf, type CatalogProduct, type FormLine } from '../utils/orderForm'

/**
 * A product to put in the order (#112): one tap adds it, or its sizes and colours open under it. A tap on one that is in the
 * order takes it off. What ran out can still be picked: the order says so, and it can go out knowingly.
 * `row`: a line of the short list in the form; without it, a card of the search's results, sizes open.
 */
const props = defineProps<{ product: CatalogProduct; lines: readonly FormLine[]; picture?: string | null; money: (minor: number) => string; row?: boolean }>()
const emit = defineEmits<{ toggle: [FormLine] }>()
const { t } = useI18n()
const open = ref(false)
const sizes = computed(() => (props.product.variants.length > 1 ? props.product.variants : []))
const single = computed(() => lineOf(props.product, props.product.variants[0]))
const has = (variantId: string | null) => props.lines.some((l) => l.key === lineKey(props.product.id, variantId))
const stock = computed(() => props.product.stock)
const shown = computed(() => sizes.value.length > 0 && (!props.row || open.value))
function press() {
  if (sizes.value.length) open.value = !open.value
  else emit('toggle', single.value)
}
</script>

<template>
  <li :class="row ? 'py-2' : 'rounded-card border border-line bg-surface p-3'">
    <div class="flex items-center gap-3">
      <ProductPicture :size="row ? 'lg' : 'xl'" :src="picture" :faded="stock !== null && stock <= 0" />
      <div class="min-w-0 flex-1">
        <p class="truncate" :class="row ? 'font-medium' : 'font-semibold'"><bdi>{{ product.title }}</bdi></p>
        <p v-if="row" class="flex flex-wrap gap-x-1 text-caption text-muted"><bdi v-if="product.price !== null">{{ money(product.price) }} ·</bdi><ChatOrderStock :stock="stock" /></p>
        <template v-else><p v-if="product.price !== null"><bdi class="font-medium tabular-nums">{{ money(product.price) }}</bdi></p><ChatOrderStock :stock="stock" /></template>
      </div>
      <UiButton
        v-if="row || !sizes.length" :icon="!sizes.length && has(single.variant_id) ? 'check' : 'plus'" variant="secondary" class="max-md:size-11"
        :aria-expanded="sizes.length ? open : undefined" :aria-pressed="sizes.length ? undefined : has(single.variant_id)" :label="t('create.pickAdd', { name: product.title })" @click="press"
      />
    </div>
    <div v-if="shown" class="mt-3">
      <p class="mb-1.5 text-caption text-muted">{{ t('inbox.orderForm.pickSize') }}</p>
      <div class="grid grid-cols-2 gap-2">
        <button
          v-for="v in sizes" :key="v.id" type="button" :aria-pressed="has(v.id)" class="flex min-h-11 min-w-0 items-center justify-between gap-2 rounded-control border px-2.5 py-1.5 text-start"
          :class="has(v.id) ? 'border-indigo bg-surface-selected text-indigo-strong' : v.stock !== null && v.stock <= 0 ? 'border-dashed border-line-strong bg-surface-sunken hover:border-indigo' : 'border-line-strong bg-surface hover:border-indigo'"
          @click="emit('toggle', lineOf(product, v))"
        >
          <span class="min-w-0"><span class="block truncate font-medium"><bdi>{{ v.title }}</bdi></span><ChatOrderStock :stock="v.stock" :quiet="has(v.id)" /></span>
          <UiIcon :name="has(v.id) ? 'check' : 'plus'" :size="16" class="shrink-0" :class="has(v.id) ? '' : 'text-muted'" />
        </button>
      </div>
    </div>
  </li>
</template>
