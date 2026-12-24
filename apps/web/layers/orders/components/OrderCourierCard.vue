<script setup lang="ts">
/**
 * "Courier for <area>" (W6, #204): the connected couriers ranked for this order's area, with the one Trik suggests
 * marked, or the one it was booked with. Read-only: booking is the shipment card's button. Where couriers are off,
 * or nothing is connected, it shows nothing.
 */
const props = defineProps<{ orderId: string; area?: string | null; refreshKey?: number }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { view } = useFeatures()
const on = computed(() => view('couriers') === 'on')

const { data } = useAsyncData(
  () => `courier-suggestion:${props.orderId}:${props.refreshKey ?? 0}`,
  async () => {
    if (!on.value) return null
    try {
      return (await call(useApi().GET('/orders/{order}/courier-suggestion', { params: { ...inWorkspace(), path: { order: props.orderId } } }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [() => props.orderId, () => props.refreshKey, on, () => session.workspaceId] },
)
const chosen = computed(() => data.value?.decision?.account_id ?? data.value?.suggested?.account_id ?? null)
const facts = (c: { delivery_rate?: number | null; avg_days_to_deliver?: number | null; finished?: number }) => [
  c.delivery_rate === null || c.delivery_rate === undefined ? '' : t('order.courier.delivered', { share: formatPercent(c.delivery_rate, locale.value, 0) }),
  c.avg_days_to_deliver === null || c.avg_days_to_deliver === undefined ? '' : t('order.courier.days', { n: formatNumber(c.avg_days_to_deliver, locale.value, { maximumFractionDigits: 1 }) }, c.avg_days_to_deliver),
  c.finished ? t('order.courier.finished', { n: formatNumber(c.finished, locale.value) }, c.finished) : t('order.courier.noHistory'),
].filter(Boolean).join(' · ')
</script>

<template>
  <section v-if="data?.candidates?.length" class="rounded-card border border-line bg-surface p-4" aria-labelledby="order-courier">
    <h2 id="order-courier" class="text-title font-semibold">{{ area ? t('order.courier.titleFor', { area }) : t('order.courier.title') }}</h2>
    <ul class="mt-3 space-y-2">
      <li v-for="c in data.candidates" :key="c.account_id" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 rounded-control border px-3 py-2" :class="c.account_id === chosen ? 'border-indigo bg-surface-selected' : 'border-line'">
        <span class="flex items-center gap-2 font-medium">
          <UiIcon :name="c.account_id === chosen ? 'checkCircle' : 'truck'" :size="16" :class="c.account_id === chosen ? 'text-indigo' : 'text-muted'" />
          <bdi>{{ c.label || c.provider }}</bdi>
          <UiChip v-if="c.account_id === chosen" tone="info">{{ data.decision ? t('order.courier.booked') : t('order.courier.suggested') }}</UiChip>
        </span>
        <span class="text-caption text-muted">{{ facts(c) }}</span>
      </li>
    </ul>
    <p class="mt-2.5 text-caption text-muted">{{ t(`order.courier.basis.${data.basis ?? 'none'}`) }}</p>
  </section>
</template>
