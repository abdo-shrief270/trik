<script setup lang="ts">
import type { Order } from '../composables/useInbox'
import { orderTone, riskLevel } from '../utils/inbox'
import { canResendConfirmation, needsDecision, nextStep, safeUrl } from '../../orders/utils/ops'

const props = defineProps<{ order: Order; canConfirm: boolean; canUpdate?: boolean; busy?: 'confirm' | 'cancel' | 'resend' | null; compact?: boolean }>()
const emit = defineEmits<{ confirm: [Order]; cancel: [Order]; resend: [Order] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()

const money = (m: Order['total'] | undefined) => formatMoney(m, locale.value)
const risk = computed(() => (props.order.risk_score ?? null) as number | null)
// The next step decides the primary action (#105): decide a change, fix the address, confirm, or book the shipment.
const step = computed(() => nextStep(props.order))
// The link goes to the order page, where booking needs `couriers.shipments.create`: without it, no link.
const bookable = computed(() => step.value === 'book_shipment' && can('couriers.shipments.create'))
const trackingUrl = computed(() => safeUrl(props.order.delivery?.tracking_url))
const open = computed(() => ['new', 'confirming', 'awaiting_deposit'].includes(props.order.status))
const address = computed(() => {
  const a = props.order.address
  if (!a) return null
  const parts = [a.street, a.building && `${t('order.building')} ${a.building}`, a.floor && `${t('order.floor')} ${a.floor}`, a.area].filter(Boolean)
  return parts.length ? parts.join('، ') : a.raw
})
</script>

<template>
  <article class="rounded-2xl border border-line bg-white p-5" :aria-label="t('order.title', { n: orderNo(order.number) })">
    <header class="flex flex-wrap items-center justify-between gap-2">
      <h3 class="font-bold" dir="ltr">#{{ orderNo(order.number) }}</h3>
      <span class="flex flex-wrap items-center gap-1.5">
        <UiBadge v-if="needsDecision(order.change_request)" tone="warning">{{ t('ops.change.badge') }}</UiBadge>
        <UiBadge :tone="orderTone(order.status)">
          <BrandMark v-if="order.status === 'confirmed'" tone="ink" :size="18" />{{ t(`order.status.${order.status}`) }}
        </UiBadge>
      </span>
    </header>

    <p v-if="step === 'fix_address' || step === 'review_change'" class="mt-3 flex items-start gap-2 rounded-lg bg-warning-bg px-3 py-2 text-sm text-warning">
      <UiIcon name="alert" :size="16" class="mt-0.5 shrink-0" />{{ t(`order.next.${step}`) }}
    </p>
    <p v-else-if="step === 'resend_deposit_link'" class="mt-3 flex items-start gap-2 rounded-lg bg-paper px-3 py-2 text-sm text-muted">
      <UiIcon name="clock" :size="16" class="mt-0.5 shrink-0" />{{ t('order.next.resend_deposit_link') }}
    </p>

    <!-- Courier and tracking (#105) -->
    <div v-if="order.delivery?.status || order.delivery?.tracking_number" class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
      <DeliveryChip :status="order.delivery?.status" />
      <span v-if="order.delivery?.courier" class="text-muted"><bdi>{{ order.delivery.courier }}</bdi></span>
      <a v-if="order.delivery?.tracking_number && trackingUrl" :href="trackingUrl" target="_blank" rel="noopener noreferrer" class="relative inline-flex items-center gap-1 font-semibold text-indigo hit-44 hover:underline">
        <bdi dir="ltr">{{ order.delivery.tracking_number }}</bdi><UiIcon name="externalLink" :size="13" /><span class="sr-only">{{ t('ui.newTab') }}</span>
      </a>
      <bdi v-else-if="order.delivery?.tracking_number" class="font-semibold" dir="ltr">{{ order.delivery.tracking_number }}</bdi>
    </div>

    <ul v-if="!compact && order.items?.length" class="mt-4 space-y-2.5">
      <li v-for="(item, i) in order.items" :key="i" class="flex items-start justify-between gap-3 text-[15px]">
        <span class="min-w-0">
          <span class="block font-medium" dir="auto">{{ item.title }}</span>
          <span class="text-sm text-muted"><template v-if="item.variant">{{ item.variant }} · </template>×{{ item.quantity }}</span>
        </span>
        <span class="shrink-0 tabular-nums" dir="ltr">{{ money(item.total) }}</span>
      </li>
    </ul>

    <dl class="mt-4 space-y-1.5 border-t border-line pt-3 text-[15px]">
      <div class="flex justify-between"><dt class="text-muted">{{ t('order.total') }}</dt><dd class="font-semibold tabular-nums" dir="ltr">{{ money(order.total) }}</dd></div>
      <div v-if="order.payment_method === 'cod'" class="flex justify-between"><dt class="text-muted">{{ t('order.cod') }}</dt><dd class="tabular-nums" dir="ltr">{{ money(order.cod_amount) }}</dd></div>
    </dl>

    <div v-if="risk !== null" class="mt-4">
      <div class="flex items-baseline justify-between text-[15px]">
        <span class="text-muted">{{ t('order.risk') }}</span>
        <span class="font-bold tabular-nums" :class="{ high: 'text-danger', medium: 'text-warning', low: 'text-success' }[riskLevel(risk)]">{{ risk }} / 100</span>
      </div>
      <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-line" role="meter" :aria-valuenow="risk" aria-valuemin="0" aria-valuemax="100" :aria-label="t('order.risk')">
        <div class="h-full rounded-full" :class="{ high: 'bg-danger', medium: 'bg-risk-medium', low: 'bg-success' }[riskLevel(risk)]" :style="{ width: `${risk}%` }" />
      </div>
    </div>

    <div v-if="!compact && address" class="mt-4 border-t border-line pt-3 text-[15px]">
      <p class="text-sm text-muted">{{ t('order.address') }}</p>
      <p class="mt-1" dir="auto">{{ address }}</p>
    </div>

    <div v-if="step === 'review_change' || (step === 'fix_address' && canUpdate) || (canConfirm && open) || bookable" class="mt-5 flex flex-wrap gap-2">
      <UiButton v-if="step === 'review_change'" size="sm" class="flex-1" :to="`/orders/${order.id}`">{{ t('ops.change.review') }}</UiButton>
      <UiButton v-else-if="step === 'fix_address' && canUpdate" size="sm" class="flex-1" :to="{ path: `/orders/${order.id}`, query: { edit: 'address' } }">{{ t('orders.fixAddress') }}</UiButton>
      <UiButton v-else-if="bookable" size="sm" variant="secondary" class="flex-1" :to="`/orders/${order.id}`"><UiIcon name="truck" :size="15" />{{ t('ops.shipment.book') }}</UiButton>
      <UiButton v-else-if="canConfirm && open && step !== 'fix_address'" size="sm" class="flex-1" :loading="busy === 'confirm'" :disabled="!!busy" @click="emit('confirm', order)">{{ t('order.confirm') }}</UiButton>
      <UiButton v-if="canConfirm && canResendConfirmation(order) && step === 'confirm'" size="sm" variant="secondary" :loading="busy === 'resend'" :disabled="!!busy" @click="emit('resend', order)">{{ t('ops.next.resend') }}</UiButton>
      <UiButton v-if="canConfirm && open" size="sm" variant="secondary" :loading="busy === 'cancel'" :disabled="!!busy" @click="emit('cancel', order)">{{ t('order.cancel') }}</UiButton>
    </div>
  </article>
</template>
