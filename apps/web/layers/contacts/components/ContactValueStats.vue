<script setup lang="ts">
import { refusalTone, type CustomerValue } from '../utils/customers'

/**
 * What a customer is worth (#74): orders, how many were delivered, how often they refuse, and what they paid.
 * `compact` is the inbox panel's four tiles; the profile shows them all. Rates are over orders that reached the door.
 */
const props = defineProps<{ value: CustomerValue; compact?: boolean }>()
const { t, locale } = useI18n()
const num = (n: number) => formatNumber(n, locale.value)
const pct = (r: number | null) => (r === null ? '—' : formatPercent(r, locale.value, 0))
const money = (amount: number | null) => (amount === null || !props.value.currency ? '—' : formatMoney({ amount, currency: props.value.currency }, locale.value))
const refusal = computed(() => refusalTone(props.value.refusal_rate))

const tiles = computed(() => {
  const v = props.value
  const all = [
    { id: 'orders', value: num(v.counts.orders), hint: v.counts.open ? t('customers.value.openN', { n: num(v.counts.open) }) : undefined },
    { id: 'delivered', value: pct(v.delivery_success_rate), hint: t('customers.value.deliveredN', { n: num(v.counts.delivered) }) },
    { id: 'refusal', value: pct(v.refusal_rate), hint: t('customers.value.refusedN', { n: num(v.counts.refused) }), tone: refusal.value },
    { id: 'lifetime', value: money(v.values.delivered), hint: undefined },
    { id: 'average', value: money(v.average_order_value), hint: undefined },
    { id: 'returned', value: num(v.counts.returned), hint: v.counts.cancelled ? t('customers.value.cancelledN', { n: num(v.counts.cancelled) }) : undefined },
  ]
  return props.compact ? all.slice(0, 4) : all
})
</script>

<template>
  <dl class="grid gap-2" :class="compact ? 'grid-cols-2' : 'grid-cols-2 lg:grid-cols-3'">
    <div
      v-for="s in tiles"
      :key="s.id"
      class="flex min-w-0 flex-col-reverse justify-end rounded-control px-3 py-3"
      :class="s.tone === 'danger' ? 'bg-danger-bg text-danger' : s.tone === 'warning' ? 'bg-warning-bg text-warning' : 'bg-paper'"
    >
      <dd class="min-w-0">
        <span class="block truncate font-display font-bold tabular-nums" :class="compact ? 'text-title' : 'text-h2'">{{ s.value }}</span>
        <span v-if="s.hint" class="block truncate text-caption" :class="s.tone && s.tone !== 'default' ? '' : 'text-muted'">{{ s.hint }}</span>
      </dd>
      <dt class="text-caption" :class="s.tone && s.tone !== 'default' ? '' : 'text-muted'">{{ t(`customers.value.${s.id}`) }}</dt>
    </div>
  </dl>
</template>
