<script setup lang="ts">
/**
 * An order's net profit in a list (W5): green, or red with a minus. An estimate (the order is not settled yet) says so to
 * whoever points at it or hears it. "—" before it is computed. `worded`: "profit EGP 212" on a card, which has no column title.
 */
const props = defineProps<{ profit: { amount: number; currency: string; estimated: boolean } | null | undefined; worded?: boolean }>()
const { t, locale } = useI18n()
const amount = computed(() => (props.profit ? formatMoney({ amount: props.profit.amount, currency: props.profit.currency }, locale.value) : ''))
const text = computed(() => (props.worded ? t('orders.profitShort', { amount: amount.value }) : amount.value))
</script>

<template>
  <span v-if="!profit" class="text-muted">—</span>
  <span v-else class="font-medium whitespace-nowrap tabular-nums" :class="profit.amount < 0 ? 'text-danger' : 'text-success'" :title="profit.estimated ? t('orders.profitEstimate') : undefined"><bdi>{{ text }}</bdi><span v-if="profit.estimated" class="sr-only"> ({{ t('orders.profitEstimate') }})</span></span>
</template>
