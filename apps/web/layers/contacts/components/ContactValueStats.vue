<script setup lang="ts">
import { refusalTone, type CustomerValue } from '../utils/customers'

/**
 * What a customer is worth (#74): orders, how many were delivered, how often they refuse, and what they paid. Rates
 * are over orders that reached the door. One strip of six on a desktop, tiles of two on a phone.
 */
const props = defineProps<{ value: CustomerValue }>()
const { t, locale } = useI18n()
const num = (n: number) => formatNumber(n, locale.value)
const pct = (r: number | null) => (r === null ? '—' : formatPercent(r, locale.value, 0))
const money = (amount: number | null) => (amount === null || !props.value.currency ? '—' : formatMoney({ amount, currency: props.value.currency }, locale.value))
const refusal = computed(() => refusalTone(props.value.refusal_rate))
const tiles = computed(() => {
  const v = props.value
  const finished = v.counts.delivered + v.counts.returned + v.counts.refused
  const of = (n: number) => (finished ? t('customers.value.ofFinished', { n: num(n), total: num(finished) }) : undefined)
  return [
    { id: 'orders', value: num(v.counts.orders), hint: v.counts.open ? t('customers.value.openN', { n: num(v.counts.open) }) : v.counts.cancelled ? t('customers.value.cancelledN', { n: num(v.counts.cancelled) }) : undefined },
    { id: 'delivered', value: pct(v.delivery_success_rate), hint: of(v.counts.delivered) },
    { id: 'refusal', value: pct(v.refusal_rate), hint: of(v.counts.refused), tone: refusal.value },
    { id: 'returnedShort', value: num(v.counts.returned), hint: t('customers.value.afterDelivery') },
    { id: 'lifetime', value: money(v.values.delivered), hint: v.counts.delivered ? t('customers.value.deliveredN', { n: num(v.counts.delivered) }) : undefined },
    { id: 'average', value: money(v.average_order_value), hint: undefined },
  ]
})
</script>

<template>
  <dl class="grid grid-cols-2 gap-px overflow-hidden rounded-card border border-line bg-line sm:grid-cols-3 xl:grid-cols-6">
    <div v-for="s in tiles" :key="s.id" class="min-w-0 bg-surface px-3.5 py-2.5">
      <dt class="text-caption text-muted">{{ t(`customers.value.${s.id}`) }}</dt>
      <dd class="min-w-0">
        <span class="block text-title font-semibold tabular-nums" :class="s.tone === 'danger' ? 'text-danger' : s.tone === 'warning' ? 'text-warning' : ''"><bdi>{{ s.value }}</bdi></span>
        <span v-if="s.hint" class="block text-caption text-muted">{{ s.hint }}</span>
      </dd>
    </div>
  </dl>
</template>
