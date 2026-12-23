<script setup lang="ts">
import type { BoardOrder } from '../composables/useBoard'
import { isCallReason, type Stage } from '../utils/board'
import { addressConfidence } from '../../orders/utils/address'

/**
 * Where an order stands: the four steps of the ladder while it waits (WhatsApp, reminder, call, SMS), then chips: its step (the animated Trik'd chip while it is being confirmed), a change the
 * customer asked for, hold / deposit / check flags, the delivery state and how sure Trik is about the address.
 */
const props = defineProps<{ order: BoardOrder; stage: Stage; playing?: boolean }>()
const { t } = useI18n()

const step = computed<{ text: string; tone: 'warn' | 'bad' | 'info' | 'mute' | 'out' }>(() => {
  const o = props.order
  if (o.next_action === 'fix_address') return { text: t('orders.needsFix'), tone: 'warn' }
  // A reason this build has no words for reads "Needs a call", never a raw code.
  if (props.stage === 'needs_call') return { text: isCallReason(o.needs_call?.reason) ? t(`board.callReason.${o.needs_call.reason}`) : t('board.stage.needs_call'), tone: 'bad' }
  if (o.status === 'cancelled') return { text: t('order.status.cancelled'), tone: 'mute' }
  return { text: t(`order.status.${o.status}`), tone: o.status === 'awaiting_deposit' ? 'warn' : o.status === 'new' ? 'out' : 'info' }
})
const done = computed(() => !['new', 'confirming', 'awaiting_deposit', 'cancelled'].includes(props.order.status))
const open = computed(() => ['new', 'awaiting_customer', 'needs_call'].includes(props.stage))
const confidence = computed(() => (props.order.next_action === 'fix_address' ? addressConfidence(props.order.address) : null))
</script>

<template>
  <span class="inline-flex flex-wrap items-center gap-1">
    <LadderStrip v-if="open && !playing" class="me-1" :ladder="order.ladder" />
    <OrderStatusChip v-if="done && !playing" :status="order.status" />
    <UiTrikChip v-else :playing="playing" :before-tone="step.tone"><template #before>{{ step.text }}</template></UiTrikChip>
    <template v-if="!playing">
      <UiChip v-if="order.change_request?.status === 'pending'" tone="info">{{ t('ops.change.badge') }}</UiChip>
      <OrderFlags :order="order" />
      <DeliveryChip :status="order.delivery?.status" :order-status="order.status" />
      <UiChip v-if="confidence" tone="mute">{{ t('orders.confidence.short', { n: confidence.score }) }}</UiChip>
    </template>
  </span>
</template>
