<script setup lang="ts">
/**
 * An order's net profit (W5): green, or red with a minus. An estimate (the order is not settled, or a cost is missing)
 * is in the text colour with a visible "est.". Without any product cost there is no profit to show: "–", which leads to
 * the product costs for who may enter them. "—" before it is computed. `worded`: "profit EGP 212" on a card, which has no
 * column title and is one link already.
 */
const props = defineProps<{ profit: { amount: number; currency: string; estimated: boolean; costed: boolean } | null | undefined; worded?: boolean; /** In a table's column: "est." goes under the amount, so the column stays narrow. */ below?: boolean }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const amount = computed(() => (props.profit?.costed ? formatMoney({ amount: props.profit.amount, currency: props.profit.currency }, locale.value) : '–'))
const text = computed(() => (props.worded ? t('orders.profitShort', { amount: amount.value }) : amount.value))
const tone = computed(() => (props.profit?.estimated ? '' : (props.profit?.amount ?? 0) < 0 ? 'text-danger' : 'text-success'))
</script>

<template>
  <span v-if="!profit" class="text-muted">—</span>
  <template v-else-if="!profit.costed">
    <span v-if="worded" class="text-muted" :title="t('orders.addCosts')">{{ text }}</span>
    <NuxtLink v-else-if="can('profit.costs.manage')" to="/settings/message-costs/products" class="relative text-muted hit-44 hover:text-indigo hover:underline" :title="t('orders.addCosts')" :aria-label="t('orders.addCosts')" @click.stop>–</NuxtLink>
    <span v-else class="text-muted" :title="t('orders.noCosts')">–<span class="sr-only"> ({{ t('orders.noCosts') }})</span></span>
  </template>
  <span v-else class="font-medium whitespace-nowrap tabular-nums" :class="tone" :title="profit.estimated ? t('orders.profitEstimate') : undefined"><bdi>{{ text }}</bdi><span v-if="profit.estimated" class="ms-1 text-caption font-normal text-muted" :class="below ? 'unstacked:ms-0 unstacked:block' : ''">{{ t('orders.est') }}</span></span>
</template>
