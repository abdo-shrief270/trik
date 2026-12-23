<script setup lang="ts">
import type { components } from '~/types/api'
import { useCourierProviders, useOpsError, useShipment } from '../composables/useOrderOps'
import { deliverySteps, deliveryMessageView, ratingTone, readyToShip, safeUrl } from '../utils/ops'

type Order = components['schemas']['Order']

/**
 * The order's shipping (#113, #114, and the "courier and tracking" of #105): the courier, the tracking number and
 * link, the steps the parcel went through, what the customer was sent about it (and why a message was skipped), the
 * review answer, and "Book shipment" for a confirmed order with no shipment yet.
 *
 *   <ShipmentCard :order="order" :can-book="can('couriers.shipments.create')" @booked="refresh()" />
 */
const props = withDefaults(defineProps<{ order: Order; canBook: boolean; level?: 2 | 3 }>(), { level: 2 })
const emit = defineEmits<{ booked: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const explain = useOpsError()

const orderId = computed(() => props.order.id)
const shipment = useShipment(orderId)
const { can } = usePermissions()
const providers = useCourierProviders()
// API gap: the only list of couriers (GET /couriers/settings) needs `couriers.settings.view`, which a role with
// `couriers.shipments.create` may lack. Say so instead of showing an empty picker.
const canSeeProviders = computed(() => can('couriers.settings.view'))
const s = computed(() => shipment.data.value)

// The order carries the same delivery facts: show them at once, the timeline when it arrives.
const status = computed(() => s.value?.delivery_status ?? props.order.delivery?.status ?? null)
const courier = computed(() => s.value?.courier ?? props.order.delivery?.courier ?? null)
const tracking = computed(() => s.value?.tracking_number ?? props.order.delivery?.tracking_number ?? null)
const trackingUrl = computed(() => safeUrl(s.value?.tracking_url ?? props.order.delivery?.tracking_url))
const steps = computed(() => deliverySteps(status.value, s.value?.events ?? []))
const messages = computed(() => (s.value?.messages ?? []).map(deliveryMessageView))
const hasShipment = computed(() => !!(status.value || tracking.value || courier.value || s.value?.shipment))
const providerName = (p: string | null) => (p ? (te(`ops.shipment.provider.${p}`) ? t(`ops.shipment.provider.${p}`) : p) : '')

// Booking
const provider = ref('')
watch(providers, (list) => {
  if (!list.includes(provider.value)) provider.value = list[0] ?? ''
}, { immediate: true })
const providerOptions = computed(() => providers.value.map((p) => ({ value: p, label: providerName(p) })))
const canBookNow = computed(() => props.canBook && !hasShipment.value && readyToShip(props.order))
async function book() {
  if (!provider.value) return
  try {
    const res = await shipment.book.run(provider.value)
    if (res === undefined) return
    toast.success(t('ops.shipment.booked', { n: res.tracking_number }))
    emit('booked')
    await shipment.load()
  } catch (e) {
    toast.error(explain(e))
  }
}

const whenAt = useWhen()
const when = (iso?: string | null) => whenAt(iso, true)
const dot = { done: 'border-success bg-success text-white', current: 'border-indigo bg-indigo text-white', upcoming: 'border-line-strong bg-surface text-muted', problem: 'border-danger bg-danger text-white' } as const
</script>

<template>
  <section :aria-label="t('ops.shipment.title')">
    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
      <component :is="level === 2 ? 'h2' : 'h3'" class="flex items-center gap-1" :class="level === 2 ? 'text-title font-semibold' : 'font-semibold'">
        {{ t('ops.shipment.title') }}
        <UiHelp :title="t('ops.shipment.title')" :text="t('help.shipment.body')" :href="helpUrl('order-shipping', locale)" />
      </component>
      <DeliveryChip :status="status" />
    </div>

    <UiSkeleton v-if="shipment.loading.value && !s && !hasShipment" class="mt-4 h-24 w-full" />
    <UiErrorState v-else-if="shipment.error.value && !hasShipment" compact class="mt-3" :message="explain(shipment.error.value)" :request-id="shipment.error.value.problem.requestId" @retry="shipment.load()" />

    <template v-else-if="hasShipment">
      <dl class="mt-4 grid grid-cols-2 gap-3 rounded-control bg-surface-sunken p-4 text-body">
        <div class="min-w-0"><dt class="text-caption text-muted">{{ t('ops.shipment.courier') }}</dt><dd class="truncate font-semibold"><bdi>{{ providerName(courier) || t('ops.shipment.unknownCourier') }}</bdi></dd></div>
        <div class="min-w-0">
          <dt class="text-caption text-muted">{{ t('ops.shipment.tracking') }}</dt>
          <dd class="font-semibold"><bdi v-if="tracking" class="break-all" dir="ltr">{{ tracking }}</bdi><span v-else class="font-normal text-muted">{{ t('ops.shipment.noTracking') }}</span></dd>
        </div>
        <div v-if="trackingUrl" class="col-span-2">
          <a :href="trackingUrl" target="_blank" rel="noopener noreferrer" class="relative inline-flex items-center gap-1.5 text-caption font-semibold text-indigo hit-44 hover:underline">
            {{ t('ops.shipment.track') }}<UiIcon name="externalLink" :size="14" /><span class="sr-only">{{ t('ui.newTab') }}</span>
          </a>
        </div>
      </dl>

      <ol class="mt-5 space-y-4" :aria-label="t('ops.shipment.steps')">
        <li v-for="step in steps" :key="step.id" class="flex items-start gap-3" :aria-current="step.state === 'current' ? 'step' : undefined">
          <span class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-chip border-2" :class="dot[step.state]" aria-hidden="true">
            <UiIcon v-if="step.state === 'done' || step.state === 'current'" name="check" :size="13" />
            <UiIcon v-else-if="step.state === 'problem'" name="alert" :size="13" />
          </span>
          <span class="min-w-0 flex-1">
            <span class="block text-body" :class="step.state === 'upcoming' ? 'text-muted' : 'font-semibold'">{{ t(`ops.delivery.${step.id}`) }}<span class="sr-only"> · {{ t(`ops.shipment.stepState.${step.state}`) }}</span></span>
            <time v-if="step.at" class="block text-caption text-muted" :datetime="step.at">{{ sentenceStart(when(step.at)) }}</time>
          </span>
        </li>
      </ol>

      <div class="mt-6 border-t border-line pt-4">
        <component :is="level === 2 ? 'h3' : 'h4'" class="flex items-center gap-1 text-caption font-semibold text-muted">
          {{ t('ops.shipment.messages') }}
          <UiHelp :title="t('ops.shipment.messages')" :text="t('help.shippingUpdates.body')" :href="helpUrl('shipping-updates', locale)" side="top" />
        </component>
        <p v-if="!messages.length" class="mt-2 text-body text-muted">{{ t('ops.shipment.noMessages') }}</p>
        <ul v-else class="mt-3 space-y-3">
          <li v-for="(m, i) in messages" :key="i" class="text-body">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-medium">{{ t(m.kindKey) }}</span>
              <UiBadge :tone="m.tone">{{ t(m.statusKey) }}</UiBadge>
              <UiBadge v-if="m.rating" :tone="ratingTone(m.rating)">{{ t(`ops.shipment.rating.${m.rating}`) }}</UiBadge>
            </div>
            <p class="text-caption text-muted"><time v-if="m.at" :datetime="m.at">{{ sentenceStart(when(m.at)) }}</time><template v-if="m.reasonKey"><template v-if="m.at"> · </template>{{ t(m.reasonKey) }}</template></p>
          </li>
        </ul>
      </div>
    </template>

    <!-- No shipment yet -->
    <template v-else>
      <p class="mt-3 text-body text-muted">{{ t(readyToShip(order) ? 'ops.shipment.none' : 'ops.shipment.notReady') }}</p>
      <template v-if="canBookNow">
        <form v-if="providers.length" class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="book">
          <UiSelect v-if="providers.length > 1" v-model="provider" class="min-w-40 flex-1" :label="t('ops.shipment.courier')" :options="providerOptions" />
          <UiButton type="submit" :loading="shipment.book.busy.value"><UiIcon name="truck" :size="16" />{{ providers.length > 1 ? t('ops.shipment.book') : t('ops.shipment.bookWith', { courier: providerName(provider) }) }}</UiButton>
        </form>
        <p v-else-if="!canSeeProviders" class="mt-3 rounded-control bg-surface-sunken px-3 py-2.5 text-caption text-muted">{{ t('ops.shipment.askAdmin') }}</p>
        <p v-else class="mt-3 rounded-control bg-surface-sunken px-3 py-2.5 text-caption text-muted">{{ t('ops.shipment.noProviders') }}</p>
      </template>
    </template>
  </section>
</template>
