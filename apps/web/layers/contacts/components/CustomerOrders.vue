<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../ui/components/UiTable.vue'

/** A customer's latest orders on their page (W11): what they bought, the total, where it got to. Cards on a phone. */
type Order = components['schemas']['Order']
const props = defineProps<{ contactId: string; total: number | null; phone: string | null }>()
const { t, locale } = useI18n()
const when = useWhen()
const { orders, failed, load, allowed } = useCustomerOrders(() => props.contactId, 5)
/** Six columns need the desktop's width: below it the orders are short rows (W11-M). */
const short = useMediaQuery('(max-width: 74.99rem)', false)
const id = useId()
/** "All orders" opens the orders list on this number, which stays out of the address. */
const orderSearch = useOrderSearch()
const columns = computed<TableColumn[]>(() => [
  { id: 'number', label: t('customers.orders.order'), primary: true, class: 'whitespace-nowrap' },
  { id: 'placed_at', label: t('customers.orders.placed'), class: 'whitespace-nowrap' },
  { id: 'items', label: t('customers.orders.items') },
  { id: 'total', label: t('customers.orders.total'), numeric: true, class: 'whitespace-nowrap' },
  { id: 'status', label: t('customers.orders.status') },
  { id: 'what', label: t('customers.orders.what') },
])
const items = (o: Order) => (o.items ?? []).map((i) => `${i.title ?? ''}${i.variant ? ` (${i.variant})` : ''}${(i.quantity ?? 1) > 1 ? ` ×${i.quantity}` : ''}`).join(t('customers.listJoin')) || '—'
const date = (iso: string | null | undefined) => when.cell(iso) || '—'
/** What the order's own fields say happened: the courier and where the parcel is, the deposit, the risk while it is open. */
function what(o: Order): string {
  const open = !['delivered', 'returned', 'cancelled'].includes(o.status)
  return [
    o.delivery?.courier,
    o.delivery?.status ? t(`customers.orders.delivery.${o.delivery.status}`) : null,
    open && o.risk_score != null ? t('customers.orders.risk', { n: formatNumber(o.risk_score, locale.value) }) : null,
    o.deposit?.due ? t(`customers.orders.deposit.${o.deposit.status}`, { amount: formatMoney(o.deposit.due, locale.value) }) : null,
  ].filter(Boolean).join(' · ')
}
</script>

<template>
  <section v-if="allowed" class="overflow-hidden rounded-card border border-line" :aria-labelledby="id">
    <div class="flex items-center gap-2 px-4 py-2.5">
      <h2 :id="id" class="font-semibold">{{ t('customers.orders.section') }}</h2>
      <span v-if="total !== null" class="text-caption text-muted tabular-nums">{{ formatNumber(total, locale) }}</span>
      <NuxtLink v-if="phone && orders?.length" to="/orders" class="relative ms-auto text-caption font-medium text-indigo hit-44 hover:underline" @click="orderSearch = phone">{{ t('customers.orders.all') }}</NuxtLink>
    </div>
    <p v-if="failed" class="flex items-center justify-between gap-2 border-t border-line px-4 py-3 text-muted">{{ t('customers.orders.failed') }}<UiButton size="sm" variant="secondary" @click="load">{{ t('ui.error.retry') }}</UiButton></p>
    <p v-else-if="orders && !orders.length" class="border-t border-line px-4 py-3 text-muted">{{ t('customers.orders.none') }}</p>
    <UiSkeletonRows v-else-if="!orders" class="border-t border-line p-4" shape="table" :rows="3" />
    <ul v-else-if="short" class="border-t border-line">
      <li v-for="o in orders" :key="o.id" class="border-b border-line-soft last:border-0">
        <NuxtLink :to="`/orders/${o.id}`" class="flex items-center gap-3 px-4 py-2.5">
          <bdi dir="ltr" class="font-semibold text-indigo">#{{ orderNo(o.number) }}</bdi>
          <span class="min-w-0 flex-1"><span class="block truncate"><bdi>{{ items(o) }}</bdi></span><span class="block text-caption text-muted">{{ date(o.placed_at) }} · <bdi>{{ formatMoney(o.total, locale) }}</bdi></span></span>
          <OrderStateChip :status="o.status" />
        </NuxtLink>
      </li>
    </ul>
    <UiTable v-else class="!rounded-none !border-x-0 !border-b-0" :caption="t('customers.orders.title')" :columns="columns" :rows="orders" :row-to="(o) => `/orders/${o.id}`" stack :stack-below="620">
      <template #cell-number="{ row: o }"><bdi dir="ltr">#{{ orderNo(o.number) }}</bdi></template>
      <template #cell-placed_at="{ row: o }">{{ date(o.placed_at) }}</template>
      <template #cell-items="{ row: o }"><span class="line-clamp-2 max-w-60"><bdi>{{ items(o) }}</bdi></span></template>
      <template #cell-total="{ row: o }"><bdi>{{ formatMoney(o.total, locale) }}</bdi></template>
      <template #cell-status="{ row: o }"><OrderStateChip :status="o.status" /></template>
      <template #cell-what="{ row: o }"><span class="text-caption text-muted"><bdi>{{ what(o) || '—' }}</bdi></span></template>
    </UiTable>
  </section>
</template>
