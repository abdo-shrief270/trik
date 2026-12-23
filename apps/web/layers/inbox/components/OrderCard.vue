<script setup lang="ts">
import type { Order } from '../composables/useInbox'
import { useOrderExtras } from '../composables/useOrderExtras'
import { orderTone, riskLevel } from '../utils/inbox'
import { canResendConfirmation, needsDecision, nextStep, safeUrl } from '../../orders/utils/ops'

/**
 * The open order beside the chat (W1, X3): what is in it, why it is risky, what it earns, where it goes, and the next
 * action. Risk, profit, the courier and the rescues each show only with their feature and permission. `compact`
 * is a row for an earlier order.
 */
const props = defineProps<{ order: Order; canConfirm: boolean; canUpdate?: boolean; busy?: 'confirm' | 'cancel' | 'resend' | null; compact?: boolean }>()
const emit = defineEmits<{ confirm: [Order]; cancel: [Order]; resend: [Order] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()

const money = (m: Order['total'] | undefined) => formatMoney(m, locale.value)
const { risk, profit, courier, rescues } = useOrderExtras(() => (props.compact ? null : props.order))
const score = computed(() => (risk.value?.score ?? props.order.risk_score ?? null) as number | null)
const level = computed(() => (score.value === null ? 'low' : risk.value?.flagged ? 'high' : riskLevel(score.value)))
const reasons = computed(() => (risk.value?.top ?? []).filter((r) => r.points > 0).map((r) => (locale.value === 'ar' ? r.text.ar : r.text.en)))
const amount = (n: number) => formatMoney({ amount: n, currency: profit.value!.currency }, locale.value)
const other = computed(() => (profit.value ? profit.value.product_cost + profit.value.return_cost + profit.value.cod_fee + profit.value.payment_fee + profit.value.message_cost : 0))

// The next step decides the primary action (#105): decide a change, fix the address, confirm, or book the shipment.
const step = computed(() => nextStep(props.order))
// The link goes to the order page, where booking needs `couriers.shipments.create`: without it, no link.
const bookable = computed(() => step.value === 'book_shipment' && can('couriers.shipments.create'))
const trackingUrl = computed(() => safeUrl(props.order.delivery?.tracking_url))
const open = computed(() => ['new', 'confirming', 'awaiting_deposit'].includes(props.order.status))
const TONE = { neutral: 'mute', indigo: 'info', success: 'ok', warning: 'warn', danger: 'bad', ink: 'info' } as const
const address = computed(() => {
  const a = props.order.address
  if (!a) return null
  const join = (parts: (string | null | undefined | false)[]) => parts.filter(Boolean).join(locale.value === 'ar' ? '، ' : ', ')
  const first = join([a.building && `${t('order.building')} ${a.building}`, a.street, a.area])
  return first ? { first, second: join([a.floor && `${t('order.floor')} ${a.floor}`, a.apartment && `${t('orders.apartment')} ${a.apartment}`, a.landmark]) } : a.raw ? { first: a.raw, second: '' } : null
})
const CONFIDENCE = { low: 'warn', fair: 'mute', good: 'ok' } as const
const confidence = computed(() => addressConfidence(props.order.address))
/** The courier the API suggests here, with how often it delivers in this area (only when it was measured). */
const suggested = computed(() => {
  const s = courier.value?.suggested
  if (!s) return null
  const c = courier.value?.candidates.find((x) => x.account_id === s.account_id)
  return { name: c?.label || s.provider || '', rate: typeof c?.delivery_rate === 'number' ? formatPercent(c.delivery_rate, locale.value, 0) : null }
})
const rescue = computed(() => rescues.value[0] ?? null)
const rescueLine = computed(() => (rescue.value ? t(`inbox.rescue.status.${rescue.value.status}`, { date: rescue.value.chosen_date ? formatDate(rescue.value.chosen_date, locale.value, 'short') : '' }) : ''))
const needsPerson = computed(() => rescue.value && ['needs_agent', 'expired', 'skipped'].includes(rescue.value.status))
</script>

<template>
  <NuxtLink v-if="compact" :to="`/orders/${order.id}`" class="flex min-h-9 items-center gap-2 rounded-control px-1.5 text-ink hover:bg-surface-hover max-md:min-h-11">
    <bdi dir="ltr" class="font-medium">#{{ orderNo(order.number) }}</bdi>
    <span class="min-w-0 flex-1 truncate text-caption text-muted">{{ formatDate(order.placed_at, locale, 'short') }} · <bdi>{{ money(order.total) }}</bdi></span>
    <UiChip v-if="order.status === 'confirmed'" tone="trik">{{ t('order.status.confirmed') }}</UiChip>
    <UiChip v-else :tone="TONE[orderTone(order.status)]">{{ t(`order.status.${order.status}`) }}</UiChip>
  </NuxtLink>
  <div v-else class="flex flex-col gap-2.5">
    <UiEndPanelSection :title="t('order.title', { n: `#${orderNo(order.number)}` })" data-order-card>
      <template #end>
        <UiChip v-if="order.status === 'confirmed'" tone="trik">{{ t('order.status.confirmed') }}</UiChip>
        <UiChip v-else :tone="TONE[orderTone(order.status)]">{{ t(`order.status.${order.status}`) }}</UiChip>
      </template>
      <p class="-mt-1 flex flex-wrap gap-x-3 text-caption">
        <NuxtLink :to="`/orders/${order.id}`" class="relative text-indigo hit-44 hover:underline">{{ t('inbox.order.open') }}</NuxtLink>
        <button v-if="canConfirm && open" type="button" class="relative text-danger hit-44 hover:underline disabled:opacity-55" :disabled="!!busy" @click="emit('cancel', order)">{{ t('order.cancel') }}</button>
      </p>

      <p v-if="step === 'fix_address' || step === 'review_change' || step === 'resend_deposit_link'" class="mt-2 flex items-start gap-1.5 rounded-control bg-warning-bg px-2.5 py-1.5 text-caption text-warning">
        <UiIcon :name="step === 'resend_deposit_link' ? 'clock' : 'alert'" :size="14" class="mt-0.5 shrink-0" />{{ t(`order.next.${step}`) }}
      </p>

      <ul v-if="order.items?.length" class="mt-2.5 space-y-2 border-t border-line-soft pt-2.5">
        <li v-for="(item, i) in order.items.slice(0, 5)" :key="i" class="flex items-start justify-between gap-3">
          <span class="min-w-0">
            <span class="block font-medium break-words" dir="auto">{{ item.title }}</span>
            <span class="text-caption text-muted"><template v-if="item.variant"><bdi>{{ item.variant }}</bdi> · </template><bdi dir="ltr">×{{ item.quantity }}</bdi></span>
          </span>
          <bdi class="shrink-0 tabular-nums">{{ money(item.total) }}</bdi>
        </li>
        <li v-if="order.items.length > 5" class="text-caption text-muted" dir="ltr">+{{ order.items.length - 5 }}</li>
      </ul>

      <div v-if="score !== null" class="mt-2.5 border-t border-line-soft pt-2.5" data-order-risk>
        <p class="flex items-baseline justify-between"><span class="text-caption text-muted">{{ t('order.risk') }}</span><bdi dir="ltr" class="font-semibold tabular-nums" :class="{ high: 'text-danger', medium: 'text-warning', low: 'text-success' }[level]">{{ score }} / 100</bdi></p>
        <UiProgress class="mt-1.5" :value="score" :label="t('order.risk')" :value-text="`${score} / 100`" :tone="({ high: 'danger', medium: 'warning', low: 'success' } as const)[level]" />
        <p v-if="reasons.length" class="mt-1.5 text-caption text-muted"><bdi>{{ reasons.slice(0, 2).join(' · ') }}</bdi></p>
        <p v-if="risk" class="text-caption text-muted">{{ t(risk.flagged ? 'inbox.order.riskOver' : 'inbox.order.riskUnder', { n: risk.threshold }) }}</p>
      </div>

      <dl class="mt-2.5 space-y-1 border-t border-line-soft pt-2.5">
        <div class="flex justify-between gap-3"><dt class="text-muted">{{ t(order.payment_method === 'cod' ? 'order.cod' : 'order.total') }}</dt><dd class="tabular-nums"><bdi>{{ money(order.payment_method === 'cod' ? order.cod_amount : order.total) }}</bdi></dd></div>
        <template v-if="profit">
          <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('inbox.order.shippingAds') }}</dt><dd class="tabular-nums"><bdi>{{ amount(-(profit.shipping_cost + profit.ad_cost)) }}</bdi></dd></div>
          <div v-if="other" class="flex justify-between gap-3"><dt class="text-muted">{{ t('inbox.order.otherCosts') }}</dt><dd class="tabular-nums"><bdi>{{ amount(-other) }}</bdi></dd></div>
          <div class="flex justify-between gap-3 font-semibold" data-order-profit><dt>{{ t(profit.estimated ? 'inbox.order.profitEstimated' : 'inbox.order.profit') }}</dt><dd class="tabular-nums" :class="profit.profit < 0 ? 'text-danger' : 'text-success'"><bdi>{{ amount(profit.profit) }}</bdi></dd></div>
        </template>
      </dl>

      <div v-if="step === 'review_change' || (step === 'fix_address' && canUpdate) || (canConfirm && open && step !== 'fix_address') || bookable" class="mt-3 flex flex-wrap gap-2">
        <UiButton v-if="step === 'review_change'" size="sm" class="flex-1" :to="`/orders/${order.id}`">{{ t('ops.change.review') }}</UiButton>
        <UiButton v-else-if="step === 'fix_address' && canUpdate" size="sm" class="flex-1" :to="{ path: `/orders/${order.id}`, query: { edit: 'address' } }">{{ t('orders.fixAddress') }}</UiButton>
        <UiButton v-else-if="bookable" size="sm" variant="secondary" class="flex-1" :to="`/orders/${order.id}`"><UiIcon name="truck" :size="14" />{{ t('ops.shipment.book') }}</UiButton>
        <template v-else-if="canConfirm && open">
          <UiButton v-if="canResendConfirmation(order) && step === 'confirm'" size="sm" variant="secondary" class="flex-1" :loading="busy === 'resend'" :disabled="!!busy" @click="emit('resend', order)">{{ t('ops.next.resend') }}</UiButton>
          <UiButton size="sm" class="flex-1" :loading="busy === 'confirm'" :disabled="!!busy" @click="emit('confirm', order)">{{ t('order.confirm') }}</UiButton>
        </template>
      </div>
      <p v-if="needsDecision(order.change_request)" class="mt-2"><UiChip tone="warn">{{ t('ops.change.badge') }}</UiChip></p>
    </UiEndPanelSection>

    <UiEndPanelSection v-if="rescue" :title="t('inbox.rescue.title')" data-rescue>
      <template v-if="needsPerson" #end><UiChip tone="warn">{{ t('inbox.rescue.needsYou') }}</UiChip></template>
      <p class="flex items-start gap-2"><UiIcon name="truck" :size="15" class="mt-0.5 shrink-0 text-danger" /><span><span class="block font-medium">{{ t('inbox.rescue.attempt', { n: formatNumber(rescue.attempt, locale) }) }}</span><span class="block text-caption text-muted">{{ rescueLine }}<template v-if="rescue.created_at"> · {{ formatDateTime(rescue.created_at, locale) }}</template></span></span></p>
      <NuxtLink :to="`/orders/${order.id}`" class="relative mt-1.5 inline-block text-caption font-medium text-indigo hit-44 hover:underline">{{ t('inbox.order.open') }}</NuxtLink>
    </UiEndPanelSection>

    <UiEndPanelSection :title="t('inbox.delivery.title')" data-delivery>
      <template v-if="confidence" #end><UiChip :tone="CONFIDENCE[confidence.level]" :icon="confidence.level === 'good' ? 'check' : undefined">{{ t('inbox.delivery.confidence', { n: formatNumber(confidence.score, locale) }) }}</UiChip></template>
      <template v-if="address"><p class="break-words" dir="auto">{{ address.first }}</p><p v-if="address.second" class="text-caption break-words text-muted" dir="auto">{{ address.second }}</p></template>
      <p v-else class="text-muted">{{ t('inbox.delivery.noAddress') }}</p>
      <div v-if="order.delivery?.status || order.delivery?.tracking_number || order.delivery?.courier || suggested" class="mt-2.5 flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-line-soft pt-2.5 text-caption">
        <UiIcon name="truck" :size="15" class="shrink-0 text-muted" />
        <template v-if="order.delivery?.status || order.delivery?.tracking_number || order.delivery?.courier">
          <bdi v-if="order.delivery.courier" class="font-medium">{{ order.delivery.courier }}</bdi>
          <DeliveryChip :status="order.delivery.status" />
          <a v-if="order.delivery.tracking_number && trackingUrl" :href="trackingUrl" target="_blank" rel="noopener noreferrer" class="relative inline-flex items-center gap-1 font-medium text-indigo hit-44 hover:underline"><bdi dir="ltr">{{ order.delivery.tracking_number }}</bdi><UiIcon name="externalLink" :size="12" /><span class="sr-only">{{ t('ui.newTab') }}</span></a>
          <bdi v-else-if="order.delivery.tracking_number" dir="ltr">{{ order.delivery.tracking_number }}</bdi>
        </template>
        <template v-else-if="suggested">
          <span class="min-w-0 flex-1"><bdi class="font-medium">{{ suggested.name }}</bdi><span v-if="suggested.rate" class="text-muted"> · {{ t('inbox.delivery.rate', { rate: suggested.rate }) }}</span></span>
          <NuxtLink v-if="can('couriers.shipments.create')" :to="`/orders/${order.id}`" class="relative font-medium text-indigo hit-44 hover:underline">{{ t('inbox.delivery.change') }}</NuxtLink>
        </template>
      </div>
    </UiEndPanelSection>
  </div>
</template>
