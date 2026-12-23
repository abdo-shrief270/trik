<script setup lang="ts">
import { stockState } from '../utils/products'

/** A stock count: a number, with a word when it is low or gone. */
defineProps<{ stock: number | null }>()
const { t, locale } = useI18n()
</script>

<template>
  <span v-if="stockState(stock) === 'untracked'" class="text-muted">{{ t('products.stock.untracked') }}</span>
  <UiChip v-else-if="stockState(stock) === 'out'" tone="bad">{{ t('products.stock.out') }}</UiChip>
  <span v-else class="inline-flex items-center gap-1.5 tabular-nums"><span :class="stockState(stock) === 'low' ? 'font-semibold text-warning' : ''">{{ formatNumber(stock, locale) }}</span><UiChip v-if="stockState(stock) === 'low'" tone="warn">{{ t('products.stock.low') }}</UiChip></span>
</template>
