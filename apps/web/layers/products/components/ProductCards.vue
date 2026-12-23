<script setup lang="ts">
import { variantNames, type Product } from '../utils/products'

/** The products on a phone (W17-M): one opens under its row. */
defineProps<{ rows: readonly Product[]; current: string | null; counts: Map<string, number> | null }>()
defineEmits<{ pick: [Product] }>()
defineSlots<{ default?: (props: { product: Product }) => unknown }>()
const { t, locale } = useI18n()
const line = (p: Product) => { const v = variantNames(p.variants); return p.variants.length ? `${v.shown.join(t('customers.listJoin'))}${v.more ? ` +${formatNumber(v.more, locale.value)}` : ''}` : t('products.noVariants') }
</script>

<template>
  <ul class="border-t border-line-soft" :aria-label="t('products.title')">
    <li v-for="p in rows" :key="p.id" class="border-b border-line-soft">
      <button type="button" class="flex w-full items-start gap-3 px-gutter py-3 text-start" :class="current === p.id ? 'bg-surface-selected' : ''" :aria-expanded="current === p.id" @click="$emit('pick', p)">
        <ProductPicture size="lg" />
        <span class="min-w-0 flex-1">
          <span class="flex flex-wrap items-center gap-1.5"><bdi class="font-medium">{{ p.title }}</bdi><UiChip v-if="p.status !== 'active'" tone="out">{{ t(`products.status.${p.status}`) }}</UiChip></span>
          <span class="block text-caption text-muted"><template v-if="p.sku"><bdi dir="ltr">{{ p.sku }}</bdi> · </template>{{ t(`products.source.${p.source}`) }}</span>
          <span class="block truncate text-caption text-muted"><bdi>{{ line(p) }}</bdi></span>
        </span>
        <span class="flex shrink-0 flex-col items-end gap-1"><bdi class="font-semibold tabular-nums">{{ p.price === null ? '—' : formatMoney({ amount: p.price, currency: p.currency }, locale) }}</bdi><span class="text-caption"><StockChip :stock="p.stock" /></span><span v-if="counts?.get(p.id)" class="text-caption font-medium text-indigo">{{ t(`products.alerts.waitingN.${pluralForm(counts.get(p.id)!, locale)}`, { n: formatNumber(counts.get(p.id)!, locale) }) }}</span></span>
      </button>
      <div v-if="current === p.id" class="border-t border-line bg-surface-selected px-gutter py-3"><slot :product="p" /></div>
    </li>
  </ul>
</template>
