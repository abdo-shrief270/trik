<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * What was ordered and what to collect (W6). Where selling in chat is on (#199), a line that is short in stock says
 * so: worth knowing before the order is confirmed. A paid deposit shows as already received; a waiting one as pending.
 */
type Order = components['schemas']['Order']
const props = defineProps<{ order: Order; placed: string }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { view } = useFeatures()
const money = (m?: { amount: number; currency: string } | null) => formatMoney(m, locale.value)
const open = computed(() => ['new', 'confirming', 'awaiting_deposit'].includes(props.order.status))
const checks = computed(() => open.value && view('chat_commerce') === 'on')

const { data: stock } = useAsyncData(
  () => `order-stock:${props.order.id}`,
  async () => {
    if (!checks.value) return null
    try {
      return (await call(useApi().GET('/orders/{order}/stock', { params: { ...inWorkspace(), path: { order: props.order.id } } }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [() => props.order.id, () => props.order.items_edited_at, checks, () => session.workspaceId] },
)
// the stock answer lists the order's lines in order: only a line that was matched to a product says anything
const lineStock = (n: number, title?: string) => {
  const l = stock.value?.lines?.[n]
  return l?.matched && l.title === title ? l : null
}
</script>

<template>
  <section class="rounded-card border border-line bg-surface p-4" aria-labelledby="order-items">
    <div class="flex flex-wrap items-baseline justify-between gap-x-3">
      <h2 id="order-items" class="text-title font-semibold">{{ t('orders.items') }}</h2>
      <p class="text-caption text-muted">{{ t('order.page.source', { store: t(`board.source.${order.source ?? 'chat'}`), at: placed }) }}</p>
    </div>
    <ul class="mt-2 divide-y divide-line-soft border-b border-line-soft">
      <li v-for="(i, n) in order.items" :key="n" class="flex items-start gap-3 py-2.5">
        <span class="min-w-0 flex-1">
          <span class="block font-medium break-words"><bdi>{{ i.title }}</bdi></span>
          <span v-if="i.variant || i.sku" class="block text-caption text-muted"><bdi v-if="i.variant">{{ i.variant }}</bdi><template v-if="i.variant && i.sku"> · </template><bdi v-if="i.sku" dir="ltr">SKU {{ i.sku }}</bdi></span>
          <UiChip v-if="lineStock(n, i.title)" class="mt-1" :tone="lineStock(n, i.title)!.available && lineStock(n, i.title)!.in_stock ? 'ok' : 'bad'">{{ lineStock(n, i.title)!.stock ? t('create.stock', { n: formatNumber(lineStock(n, i.title)!.stock!, locale) }) : t(lineStock(n, i.title)!.in_stock ? 'create.stockIn' : 'create.stockOut') }}</UiChip>
        </span>
        <bdi class="shrink-0 text-muted tabular-nums" dir="ltr">{{ i.quantity }} × {{ money(i.unit_price) }}</bdi>
        <bdi class="min-w-20 shrink-0 text-end font-semibold tabular-nums">{{ money(i.total) }}</bdi>
      </li>
    </ul>
    <dl class="mt-2.5 space-y-1 sm:ms-auto sm:max-w-80">
      <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('orders.subtotal') }}</dt><dd><bdi>{{ money(order.subtotal) }}</bdi></dd></div>
      <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('orders.shipping') }}</dt><dd><bdi>{{ money(order.shipping) }}</bdi></dd></div>
      <div v-if="order.discount?.amount" class="flex justify-between gap-3"><dt class="text-muted">{{ t('orders.discount') }}</dt><dd dir="ltr"><bdi>−{{ money(order.discount) }}</bdi></dd></div>
      <div class="flex justify-between gap-3 font-semibold"><dt>{{ t('order.total') }}</dt><dd><bdi>{{ money(order.total) }}</bdi></dd></div>
      <div v-if="order.deposit && order.deposit.status !== 'waived'" class="flex justify-between gap-3">
        <dt class="text-muted">{{ t(order.deposit.status === 'paid' ? 'order.page.depositPaid' : 'order.page.depositPending') }}</dt>
        <dd dir="ltr"><bdi>{{ order.deposit.status === 'paid' ? '−' : '' }}{{ money(order.deposit.paid ?? order.deposit.due) }}</bdi></dd>
      </div>
      <div class="flex justify-between gap-3">
        <dt class="flex items-center gap-1 text-muted">{{ order.payment_method === 'cod' ? t('order.cod') : t('board.prepaid') }}<UiHelp :title="t('help.payment.title')" :text="t('help.payment.body')" :href="helpUrl('board-row', locale)" side="top" /></dt>
        <dd><bdi>{{ money(order.cod_amount) }}</bdi></dd>
      </div>
    </dl>
  </section>
</template>
