<script setup lang="ts">
/**
 * The order behind the call in hand (W4): what was ordered and what to collect, its refusal risk, the steps tried
 * so far, and where it goes. Read-only here: changes happen on the order page.
 */
const props = defineProps<{ orderId: string; refreshKey?: number; governorate: (code?: string | null) => string | null }>()
const emit = defineEmits<{ close: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()

const { data: order, status, refresh } = useAsyncData(
  () => `call-order:${props.orderId}:${props.refreshKey ?? 0}`,
  async () => {
    try {
      return (await call(useApi().GET('/orders/{order}', { params: { ...inWorkspace(), path: { order: props.orderId } } }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [() => props.orderId, () => props.refreshKey, () => session.workspaceId] },
)
// The customer may answer on WhatsApp while they are on the phone: what is on screen is the order as it is now.
const soon = settle(() => refresh())
onRealtime((e) => ((e.type === 'order.updated' && e.id === props.orderId) || (e.type === 'change_request.updated' && e.order_id === props.orderId) || e.type === 'resync') && soon())
const waiting = useDelayedLoading(() => status.value === 'pending' && !order.value)
const money = (m?: { amount: number; currency: string }) => formatMoney(m, locale.value)
const addressLine = computed(() => {
  const a = order.value?.address
  if (!a) return ''
  return a.line || [a.street, a.area, props.governorate(a.governorate)].filter(Boolean).join(locale.value === 'ar' ? '، ' : ', ') || a.raw || ''
})
</script>

<template>
  <UiEndPanel :title="order ? t('order.title', { n: `#${orderNo(order.number)}` }) : t('calls.order')" @close="emit('close')">
    <template v-if="order" #actions><OrderStatusChip :status="order.status" /></template>
    <UiSkeletonRows v-if="waiting" shape="lines" :rows="6" />
    <UiEmptyState v-else-if="!order && status !== 'pending'" compact icon="orders" :title="t('orders.notFound')" />
    <template v-else-if="order">
      <UiEndPanelSection :title="t('orders.items')">
        <ul class="space-y-1.5">
          <li v-for="(i, n) in order.items" :key="n" class="flex items-start justify-between gap-3">
            <span class="min-w-0"><span class="block truncate"><bdi>{{ i.title }}</bdi></span><span class="block text-caption text-muted"><bdi>{{ [i.variant, `×${i.quantity}`].filter(Boolean).join(' · ') }}</bdi></span></span>
            <bdi class="shrink-0 tabular-nums">{{ money(i.total) }}</bdi>
          </li>
        </ul>
        <dl class="mt-2.5 space-y-1 border-t border-line-soft pt-2.5">
          <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('orders.shipping') }}</dt><dd><bdi>{{ money(order.shipping) }}</bdi></dd></div>
          <div class="flex justify-between gap-3 font-semibold"><dt>{{ order.payment_method === 'cod' ? t('order.cod') : t('board.prepaid') }}</dt><dd><bdi>{{ money(order.cod_amount) }}</bdi></dd></div>
        </dl>
        <p class="mt-2.5 flex flex-wrap gap-x-3 gap-y-1 text-caption">
          <NuxtLink :to="`/orders/${order.id}`" class="font-medium text-indigo hover:underline">{{ t('orders.openPage') }}</NuxtLink>
          <NuxtLink v-if="can('orders.orders.update')" :to="{ path: `/orders/${order.id}`, query: { edit: 'address' } }" class="font-medium text-indigo hover:underline">{{ t('orders.editAddress') }}</NuxtLink>
          <NuxtLink v-if="order.conversation_id" :to="{ path: '/inbox', query: { c: order.conversation_id } }" class="font-medium text-indigo hover:underline">{{ t('board.openChat') }}</NuxtLink>
        </p>
      </UiEndPanelSection>

      <OrderRisk :order-id="order.id" class="rounded-card border border-line bg-surface px-3 py-2.5 empty:hidden" />
      <OrderPowerups :order="order" compact @changed="refresh()" />

      <UiEndPanelSection :title="t('board.panel.address')">
        <template #end><AddressConfidence :address="order.address" brief /></template>
        <p v-if="addressLine"><bdi>{{ addressLine }}</bdi></p>
        <p v-else class="text-muted">{{ t('orders.noAddress') }}</p>
        <p v-if="order.delivery?.courier" class="mt-1 text-caption text-muted"><bdi>{{ order.delivery.courier }}</bdi></p>
      </UiEndPanelSection>
      <UiEndPanelSection v-if="order.note" :title="t('orders.note')"><p class="whitespace-pre-line"><bdi>{{ order.note }}</bdi></p></UiEndPanelSection>
    </template>
  </UiEndPanel>
</template>
