<script setup lang="ts">
import type { components } from '~/types/api'
import { paymentKind } from '../utils/orders'

/** The orders list on a phone (W5-M): who and how much, where and when, then the status, how it is paid and the courier. */
type Order = components['schemas']['Order']
defineProps<{ rows: Order[]; city: (o: Order) => string; hasMore: boolean; loadingMore: boolean }>()
const emit = defineEmits<{ loadMore: [] }>()
const { t, locale } = useI18n()
</script>

<template>
  <div>
    <ul class="divide-y divide-line-soft border-y border-line-soft">
      <li v-for="o in rows" :key="o.id">
        <NuxtLink :to="`/orders/${o.id}`" class="block px-gutter py-3 transition-colors duration-fast hover:bg-surface-hover">
          <span class="flex items-baseline justify-between gap-3">
            <span class="min-w-0 truncate font-medium"><bdi :dir="o.customer?.name ? 'auto' : 'ltr'">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi> <bdi dir="ltr" class="ms-1 font-semibold text-indigo">#{{ orderNo(o.number) }}</bdi></span>
            <bdi class="shrink-0 font-semibold">{{ formatMoney(o.total, locale) }}</bdi>
          </span>
          <span class="block truncate text-caption text-muted"><bdi>{{ city(o) }}</bdi><template v-if="city(o)"> · </template>{{ shortTime(o.placed_at, locale) }}</span>
          <span class="mt-1.5 flex items-center justify-between gap-2">
            <span class="flex min-w-0 flex-wrap items-center gap-1">
              <OrderStatusChip :status="o.status" />
              <UiChip tone="mute">{{ t(`orders.pay.${paymentKind(o)}`) }}</UiChip>
              <UiChip v-if="o.address?.needs_fix || o.next_action === 'fix_address'" tone="warn" icon="alert">{{ t('orders.needsFix') }}</UiChip>
              <UiChip v-if="o.change_request?.status === 'pending'" tone="info">{{ t('ops.change.badge') }}</UiChip>
              <DeliveryChip :status="o.delivery?.status" />
            </span>
            <span class="shrink-0 text-caption text-muted"><bdi>{{ o.delivery?.courier || '—' }}</bdi></span>
          </span>
        </NuxtLink>
      </li>
    </ul>
    <div class="px-gutter py-2.5"><UiPagination :loaded="rows.length" :has-more="hasMore" :loading="loadingMore" @load-more="emit('loadMore')" /></div>
  </div>
</template>
