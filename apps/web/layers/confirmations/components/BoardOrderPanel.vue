<script setup lang="ts">
import { riskLevel } from '../../inbox/utils/inbox'
import type { BoardOrder } from '../composables/useBoard'
import { confirmBlock } from '../utils/board'
import { canResendConfirmation } from '../../orders/utils/ops'

/**
 * One order beside the board (W8): the change the customer asked for, hold and deposit, refusal risk, the address,
 * shipping, and where its WhatsApp confirmation stands with the timeline. Confirm, resend and cancel stay at the
 * foot. From 1200 px it is the end panel; below that the same content is a drawer or a bottom sheet (UiFrame).
 */
const props = defineProps<{ order: BoardOrder; canConfirm: boolean; canUpdate: boolean; canReply: boolean; canBook: boolean; busy: 'cancel' | 'resend' | null; playing: boolean; governorate: (code?: string | null) => string | null; /** The shop's own risk line, as the board's rows use it. */ bands?: { high_from: number; medium_from: number } | null }>()
const emit = defineEmits<{ close: []; confirm: [BoardOrder]; cancel: [BoardOrder]; resend: [BoardOrder]; changed: [BoardOrder] }>()
const { t, locale } = useI18n()
const when = useWhen()
const asked = ref(0)
const pending = computed(() => ['new', 'confirming', 'awaiting_deposit'].includes(props.order.status))
const block = computed(() => confirmBlock(props.order))
const shippable = computed(() => !!props.order.delivery?.status || !!props.order.delivery?.tracking_number || ['confirmed', 'ready_to_ship', 'shipped', 'delivered', 'returned'].includes(props.order.status))
const needsFix = computed(() => props.order.next_action === 'fix_address' || !!props.order.address?.needs_fix)
const title = computed(() => [t('order.title', { n: `#${orderNo(props.order.number)}` }), props.order.customer?.name].filter(Boolean).join(' · '))
const placed = computed(() => when(props.order.placed_at))
const addressLine = computed(() => {
  const a = props.order.address
  if (!a) return ''
  return a.line || [a.street, a.area, props.governorate(a.governorate)].filter(Boolean).join(locale.value === 'ar' ? '، ' : ', ') || a.raw || ''
})
function changed() {
  asked.value++
  emit('changed', props.order)
}
</script>

<template>
  <UiEndPanel :title="title" @close="emit('close')">
    <template #avatar><UiAvatar :id="order.contact_id" :name="order.customer?.name || '?'" size="md" /></template>
    <template #subtitle>
      {{ t(`board.source.${order.source ?? 'chat'}`) }}<template v-if="placed"> · {{ placed }}</template> ·
      <NuxtLink :to="`/orders/${order.id}`" class="font-medium text-indigo hover:underline">{{ t('board.panel.page') }}</NuxtLink>
    </template>
    <template #actions>
      <UiButton v-if="order.conversation_id" icon="chat" :label="t('board.openChat')" variant="ghost" size="sm" :to="{ path: '/inbox', query: { c: order.conversation_id } }" />
    </template>

    <div class="flex flex-wrap items-center gap-1">
      <UiTrikChip v-if="playing" playing />
      <OrderStatusChip v-else :status="order.status" />
      <OrderFlags :order="order" />
      <UiChip v-if="order.risk_score !== null && order.risk_score !== undefined" :tone="({ high: 'bad', medium: 'warn', low: 'mute' } as const)[riskLevel(order.risk_score, bands)]">{{ t('calls.risk', { n: order.risk_score }) }}</UiChip>
      <bdi class="ms-auto font-semibold">{{ formatMoney(order.total, locale) }}</bdi>
    </div>

    <!-- What the customer asked to change (#111): decide it here -->
    <ChangeRequestCard :order="order" :can-update="canUpdate" :can-reply="canReply" narrow :level="3" class="rounded-card border border-indigo bg-surface px-3 py-2.5" @changed="changed" />

    <!-- Held, deposit, the confirmation ladder -->
    <OrderPowerups :order="order" compact @changed="changed" />

    <OrderRisk :order-id="order.id" class="rounded-card border border-line bg-surface px-3 py-2.5 empty:hidden" />

    <UiEndPanelSection :title="t('board.panel.address')">
      <template #end><AddressConfidence :address="order.address" brief /><UiChip v-if="needsFix" tone="warn" icon="alert">{{ t('orders.needsFix') }}</UiChip></template>
      <p v-if="addressLine"><bdi>{{ addressLine }}</bdi></p>
      <p v-else class="text-muted">{{ t('orders.noAddress') }}</p>
      <p v-if="order.address?.landmark && !order.address?.line" class="text-caption text-muted"><bdi>{{ order.address.landmark }}</bdi></p>
      <AddressConfidence v-if="needsFix" :address="order.address" detail class="mt-3" />
      <AddressAsk v-if="needsFix" :order-id="order.id" :pending="pending" class="mt-3" @asked="asked++" />
      <UiButton v-if="canUpdate" :to="{ path: `/orders/${order.id}`, query: { edit: 'address' } }" size="sm" variant="secondary" class="mt-2.5"><UiIcon name="edit" :size="14" />{{ t('orders.editAddress') }}</UiButton>
    </UiEndPanelSection>

    <!-- Courier, tracking and the delivery messages, once there is a shipment (or one can be booked) -->
    <ShipmentCard v-if="shippable" :order="order" :can-book="canBook" :level="3" class="rounded-card border border-line bg-surface px-3 py-2.5" @booked="changed" />

    <OrderActivity :order-id="order.id" :refresh-key="asked" class="rounded-card border border-line bg-surface px-3 py-2.5" />

    <template v-if="canConfirm && pending" #footer>
      <UiButton v-if="!block" size="sm" :disabled="playing || !!busy" @click="emit('confirm', order)"><UiIcon name="check" :size="14" />{{ t('order.confirm') }}</UiButton>
      <UiButton v-else-if="block === 'address' && canUpdate" size="sm" :to="{ path: `/orders/${order.id}`, query: { edit: 'address' } }">{{ t('orders.fixAddress') }}</UiButton>
      <UiButton v-if="canResendConfirmation(order)" size="sm" variant="secondary" :loading="busy === 'resend'" :disabled="playing || !!busy" @click="emit('resend', order)">{{ t('ops.next.resend') }}</UiButton>
      <UiButton size="sm" variant="danger-quiet" :loading="busy === 'cancel'" :disabled="playing || !!busy" @click="emit('cancel', order)">{{ t('order.cancel') }}</UiButton>
      <p v-if="block === 'change' || block === 'held' || block === 'deposit'" class="basis-full text-caption text-muted">{{ t(`board.panel.blocked.${block}`) }}</p>
    </template>
  </UiEndPanel>
</template>
