<script setup lang="ts">
import type { BoardOrder } from '../composables/useBoard'

/** One order from the board: the card, where its WhatsApp confirmation stands, and its timeline. */
const props = defineProps<{ order: BoardOrder | null; canConfirm: boolean; canUpdate: boolean; canReply: boolean; canBook: boolean; busy: 'confirm' | 'cancel' | 'resend' | null }>()
const emit = defineEmits<{ close: []; confirm: [BoardOrder]; cancel: [BoardOrder]; resend: [BoardOrder]; changed: [BoardOrder] }>()
const { t, locale } = useI18n()
const asked = ref(0)
const pending = computed(() => !!props.order && ['new', 'confirming', 'awaiting_deposit'].includes(props.order.status))

const shippable = computed(() => !!props.order && (!!props.order.delivery?.status || !!props.order.delivery?.tracking_number || ['confirmed', 'ready_to_ship', 'shipped', 'delivered', 'returned'].includes(props.order.status)))

const open = computed({ get: () => !!props.order, set: (v) => !v && emit('close') })
</script>

<template>
  <UiModal v-model="open" side :title="order ? t('order.title', { n: `#${orderNo(order.number)}` }) : ''">
    <template v-if="order">
      <OrderCard :order="order" :can-confirm="canConfirm" :can-update="canUpdate" :busy="busy" @confirm="emit('confirm', order)" @cancel="emit('cancel', order)" @resend="emit('resend', order)" />
      <OrderFlags :order="order" class="mt-3" />
      <OrderPowerups :order="order" compact class="mt-4" @changed="asked++; emit('changed', order)" />
      <UiButton :to="`/orders/${order.id}`" variant="ghost" size="sm" class="mt-3">{{ t('orders.openPage') }}<UiIcon name="chevronRight" :size="16" /></UiButton>

      <!-- The address needs fixing: how sure Trik is, ask the customer, or fix it by hand -->
      <section v-if="order.next_action === 'fix_address' || order.address?.needs_fix" class="mt-6 rounded-xl border border-line p-4" :aria-label="t('orders.needsFix')">
        <h3 class="flex items-center gap-1 font-bold">
          {{ t('orders.needsFix') }}
          <UiHelp :title="t('help.needsFix.title')" :text="t('help.needsFix.body')" :href="helpUrl('address-capture', locale)" />
        </h3>
        <AddressConfidence :address="order.address" detail class="mt-3" />
        <AddressAsk :order-id="order.id" :pending="pending" class="mt-4" @asked="asked++" />
        <UiButton v-if="canUpdate" :to="{ path: `/orders/${order.id}`, query: { edit: 'address' } }" size="sm" variant="secondary" class="mt-3"><UiIcon name="rules" :size="15" />{{ t('orders.editAddress') }}</UiButton>
      </section>

      <!-- What the customer asked to change (#111): decide it here -->
      <ChangeRequestCard :order="order" :can-update="canUpdate" :can-reply="canReply" narrow :level="3" class="mt-6 rounded-xl border border-line p-4" @changed="asked++; emit('changed', order)" />

      <!-- Courier, tracking and the delivery messages, once there is a shipment (or one can be booked) -->
      <ShipmentCard v-if="shippable" :order="order" :can-book="canBook" :level="3" class="mt-6 rounded-xl border border-line p-4" @booked="asked++; emit('changed', order)" />

      <OrderRisk :order-id="order.id" class="mt-6 rounded-xl border border-line p-4" />
      <OrderActivity :order-id="order.id" :refresh-key="asked" class="mt-6" />
    </template>
  </UiModal>
</template>
