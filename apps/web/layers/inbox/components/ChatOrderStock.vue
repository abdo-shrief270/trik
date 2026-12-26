<script setup lang="ts">
/** "6 in stock", "Only 2 left", "Out of stock"; nothing where the shop doesn't count it. */
const props = defineProps<{ stock: number | null; /** On a chosen (coloured) button. */ quiet?: boolean }>()
const { t, locale } = useI18n()
const LOW = 5
const tone = computed(() => (props.quiet || props.stock === null ? '' : props.stock <= 0 ? 'text-danger' : props.stock <= LOW ? 'text-warning' : 'text-muted'))
const words = computed(() => {
  if (props.stock === null) return t('create.stockIn')
  if (props.stock <= 0) return t('create.stockOut')
  return t(props.stock <= LOW ? 'inbox.orderForm.stockLow' : 'create.stock', { n: formatNumber(props.stock, locale.value) })
})
</script>

<template><span class="block text-caption" :class="tone">{{ words }}</span></template>
