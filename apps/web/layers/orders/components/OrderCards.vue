<script setup lang="ts">
import type { components } from '~/types/api'
import { paymentKind } from '../utils/orders'

/** The orders list on a phone (W5-M): who and how much, where and when, then the status, how it is paid and the courier. */
type Order = components['schemas']['Order']
defineProps<{ rows: Order[]; city: (o: Order) => string; /** This person sees each order's net profit. */ profit?: boolean; total?: number | null; hasMore: boolean; loadingMore: boolean; /** Rows carry a checkbox (while orders are being handed to couriers). */ selecting?: boolean }>()
const selected = defineModel<string[]>('selected', { default: () => [] })
const toggle = (id: string) => (selected.value = selected.value.includes(id) ? selected.value.filter((x) => x !== id) : [...selected.value, id])
const emit = defineEmits<{ loadMore: [] }>()
const { t, locale } = useI18n()
const when = useWhen()
</script>

<template>
  <div>
    <ul class="divide-y divide-line-soft border-y border-line-soft">
      <li v-for="o in rows" :key="o.id" class="flex" :class="selected.includes(o.id) ? 'bg-surface-selected' : ''">
        <UiCheckbox v-if="selecting" class="ms-4 mt-3" :model-value="selected.includes(o.id)" :label="t('board.rowLabel', { n: orderNo(o.number) })" hide-label @update:model-value="toggle(o.id)" />
        <NuxtLink :to="`/orders/${o.id}`" class="block min-w-0 flex-1 px-gutter py-3 transition-colors duration-fast hover:bg-surface-hover">
          <span class="flex items-baseline justify-between gap-3">
            <span class="flex min-w-0 gap-1.5 font-medium"><bdi class="min-w-0 truncate" :dir="o.customer?.name ? 'auto' : 'ltr'">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi><bdi dir="ltr" class="shrink-0 font-semibold text-indigo">#{{ orderNo(o.number) }}</bdi></span>
            <bdi class="shrink-0 font-semibold">{{ formatMoney(o.total, locale) }}</bdi>
          </span>
          <span class="flex items-baseline justify-between gap-3 text-caption text-muted">
            <span class="min-w-0 truncate"><bdi>{{ city(o) }}</bdi><template v-if="city(o)"> · </template>{{ city(o) ? when(o.placed_at) : when.cell(o.placed_at) }}</span>
            <NetProfit v-if="profit && o.net_profit" class="shrink-0" :profit="o.net_profit" worded />
          </span>
          <span class="mt-1.5 flex items-center justify-between gap-2">
            <span class="flex min-w-0 flex-wrap items-center gap-1">
              <OrderStatusChip :status="o.status" />
              <UiChip tone="mute">{{ t(`orders.pay.${paymentKind(o)}`) }}</UiChip>
              <UiChip v-if="o.address?.needs_fix || o.next_action === 'fix_address'" tone="warn" icon="alert">{{ t('orders.needsFix') }}</UiChip>
              <UiChip v-if="o.change_request?.status === 'pending'" tone="info">{{ t('ops.change.badge') }}</UiChip>
              <DeliveryChip :status="o.delivery?.status" :order-status="o.status" />
            </span>
            <span v-if="o.delivery?.courier" class="shrink-0 text-caption text-muted"><bdi>{{ o.delivery.courier }}</bdi></span>
          </span>
        </NuxtLink>
      </li>
    </ul>
    <div class="px-gutter py-2.5"><UiPagination :loaded="rows.length" :total="total" :has-more="hasMore" :loading="loadingMore" @load-more="emit('loadMore')" /></div>
  </div>
</template>
