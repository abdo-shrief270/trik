<script setup lang="ts">
/**
 * "Profit if delivered" (W6): what the order earns after products, shipping, ads, fees and messages, from the
 * profit module (#220). Only where profit is on and for people who may see finance; nothing otherwise. A part the
 * workspace has not entered yet (a product cost, a courier price) is named instead of guessed.
 */
const props = defineProps<{ orderId: string; refreshKey?: number }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { view } = useFeatures()
const allowed = computed(() => view('profit') === 'on' && can('profit.finance.read'))

const { data } = useAsyncData(
  () => `order-profit:${props.orderId}:${props.refreshKey ?? 0}`,
  async () => {
    if (!allowed.value) return null
    try {
      return (await call(useApi().GET('/profit/orders/{order}', { params: { ...inWorkspace(), path: { order: props.orderId } } }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [() => props.orderId, () => props.refreshKey, allowed, () => session.workspaceId] },
)
const money = (amount: number) => formatMoney({ amount, currency: data.value?.currency ?? 'EGP' }, locale.value)
const COSTS = ['product_cost', 'shipping_cost', 'ad_cost', 'cod_fee', 'payment_fee', 'message_cost', 'return_cost'] as const
const costs = computed(() => COSTS.map((k) => ({ key: k, amount: data.value?.[k] ?? 0 })).filter((c) => c.amount !== 0))
const missing = computed(() => (data.value?.missing ?? []).map((m) => t(`order.profit.missing.${m}`)))
</script>

<template>
  <section v-if="data" class="rounded-card border border-line bg-surface p-4" aria-labelledby="order-profit">
    <div class="flex items-center justify-between gap-3">
      <h2 id="order-profit" class="text-title font-semibold">{{ t(`order.profit.title.${data.outcome ?? 'open'}`) }}</h2>
      <UiChip v-if="data.estimated" tone="mute">{{ t('order.profit.estimate') }}</UiChip>
    </div>
    <dl class="mt-3 space-y-2">
      <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('order.profit.revenue') }}</dt><dd><bdi>{{ money(data.revenue ?? 0) }}</bdi></dd></div>
      <div v-for="c in costs" :key="c.key" class="flex justify-between gap-3"><dt class="text-muted">{{ t(`order.profit.${c.key}`) }}</dt><dd dir="ltr">−<bdi>{{ money(c.amount) }}</bdi></dd></div>
      <div class="flex justify-between gap-3 border-t border-line pt-2.5 font-semibold">
        <dt>{{ t('order.profit.net') }}</dt>
        <dd><NetProfit :profit="{ amount: data.profit, currency: data.currency, estimated: data.estimated, costed: data.costed }" /></dd>
      </div>
    </dl>
    <p v-if="missing.length" class="mt-2.5 text-caption text-muted">{{ t('order.profit.missingNote', { parts: missing.join(locale === 'ar' ? '، ' : ', ') }) }}</p>
  </section>
</template>
