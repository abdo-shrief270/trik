<script setup lang="ts">
import type { Order } from '../composables/useInbox'
import { toWhom, type FormLine, type PlacedOrder } from '../utils/orderForm'

/**
 * The order is saved (#112): what the customer got, and what happens next. It says only what is so: a paid order sends no
 * message, a shop whose confirmations are off neither, and a deposit's message can stay behind a closed 24-hour window.
 * `live`: the order as the chat has it now, so a customer's answer shows here too.
 */
const props = defineProps<{ placed: PlacedOrder; live?: Order | null; name: string; money: (minor: number) => string; /** What was sent, and its pictures: the order keeps no product, only its name. */ sent: readonly FormLine[]; pictures: Record<string, string | null> }>()
defineEmits<{ close: [] }>()
const { t, locale } = useI18n()
const when = useWhen()
const order = computed(() => props.live ?? props.placed.order)
const number = computed(() => orderNo(props.placed.order.number))
const num = (n: number) => formatNumber(n, locale.value)
const at = computed(() => props.placed.order.placed_at ?? new Date().toISOString())
const to = computed(() => toWhom(props.name, locale.value))

type Kind = 'asked' | 'deposit' | 'depositUntold' | 'depositFailed' | 'paid' | 'saved'
const kind = computed<Kind>(() => {
  const p = props.placed
  if (p.deposit_failed || (!p.deposit && p.order.status === 'awaiting_deposit')) return 'depositFailed'
  if (p.deposit) return p.deposit.message === 'skipped' ? 'depositUntold' : 'deposit'
  if (p.order.payment_method === 'prepaid') return 'paid'
  return p.confirmation.asks ? 'asked' : 'saved'
})
/** The order moved on by itself: a duplicate or a risky one goes to a person before any message. */
const needsCall = computed(() => !!props.live?.needs_call || !!props.live?.hold)
const confirmed = computed(() => props.live?.status === 'confirmed')
const sentOne = computed(() => (kind.value === 'asked' || kind.value === 'deposit') && !needsCall.value)
const warns = computed(() => kind.value === 'depositUntold' || kind.value === 'depositFailed' || needsCall.value)
const title = computed(() => t(`inbox.orderForm.saved.title.${needsCall.value ? 'saved' : kind.value}`, { n: number.value }))
const body = computed(() => (needsCall.value ? t('inbox.orderForm.saved.body.needsCall', { to: to.value }) : kind.value === 'saved'
  ? t(`inbox.orderForm.after.noAsk.${props.placed.confirmation.reason ?? 'off'}`)
  : t(`inbox.orderForm.saved.body.${kind.value}`, { name: props.name, to: to.value, amount: props.placed.deposit?.amount ? formatMoney(props.placed.deposit.amount, locale.value) : '' })))
const chip = computed(() => {
  if (confirmed.value) return null
  if (kind.value === 'asked') return t('inbox.orderForm.saved.waiting', { name: props.name })
  if (kind.value === 'deposit' || kind.value === 'depositUntold') return t('inbox.orderForm.saved.waitingDeposit')
  return null
})

interface Step { what: string; when: string; icon: IconName; done: boolean }
const next = computed<Step[]>(() => {
  const s = (key: string, whenText: string, icon: IconName, done = false): Step => ({ what: t(`inbox.orderForm.saved.next.${key}`), when: whenText, icon, done })
  const c = props.placed.confirmation
  switch (kind.value) {
    case 'asked': return needsCall.value ? [] : [
      s('asked', when.cell(at.value), 'check', true),
      ...(c.reminder_at ? [s('reminder', when.cell(c.reminder_at), 'bell')] : []),
      ...(c.call_at ? [s('call', when.cell(c.call_at), 'call')] : []),
    ]
    case 'deposit': return [s('depositAsked', when.cell(at.value), 'check', true), s('depositPaid', t('inbox.orderForm.saved.next.depositPaidWhen'), 'card'), ...(props.placed.deposit?.expires_at ? [s('depositLate', when.cell(props.placed.deposit.expires_at), 'call')] : [])]
    case 'depositUntold': return [s('tellThem', t('inbox.orderForm.saved.next.tellThemWhen'), 'send'), s('depositPaid', t('inbox.orderForm.saved.next.depositPaidWhen'), 'card')]
    case 'depositFailed': return [s('askAgain', t('inbox.orderForm.saved.next.askAgainWhen'), 'card')]
    case 'paid': return [s('paidCheck', t('inbox.orderForm.saved.next.paidCheckWhen'), 'card'), s('confirmIt', t('inbox.orderForm.saved.next.confirmItWhen'), 'check')]
    default: return [s('confirmIt', t('inbox.orderForm.saved.next.callThem', { name: props.name }), 'call')]
  }
})
const lines = computed(() => (props.placed.order.items ?? []).map((l, i) => {
  const sent = props.sent[i]
  return { ...l, picture: sent?.product_id && sent.title === l.title ? props.pictures[sent.product_id] ?? null : null }
}))
const included = computed(() => {
  const o = props.placed.order
  const fee = o.shipping?.amount ?? 0
  const off = o.discount?.amount ?? 0
  return fee && off ? t('inbox.orderForm.saved.includesBoth', { fee: props.money(fee), off: props.money(off) }) : fee ? t('inbox.orderForm.saved.includesFee', { fee: props.money(fee) }) : off ? t('inbox.orderForm.saved.includesOff', { off: props.money(off) }) : ''
})
const paid = computed(() => props.placed.order.payment_method === 'prepaid')
const collect = computed(() => (props.placed.order.cod_amount?.amount ?? 0) - (props.placed.deposit?.amount?.amount ?? 0))
const soldShort = computed(() => props.placed.order.checks?.includes('sold_without_stock'))
</script>

<template>
  <div class="flex flex-1 flex-col" data-order-saved>
    <div class="flex flex-1 flex-col gap-2.5 p-3">
      <section class="rounded-card border border-line bg-surface px-4 py-5 text-center" role="status">
        <span class="mx-auto grid size-11 place-items-center rounded-pill" :class="warns ? 'bg-warning-bg text-warning' : 'bg-success-bg text-success'"><UiIcon :name="warns ? 'alert' : sentOne ? 'send' : 'check'" :size="20" /></span>
        <p class="mt-3 text-title font-semibold text-balance">{{ title }}</p>
        <p class="mt-1 text-muted text-balance">{{ body }}</p>
        <p v-if="placed.repeated" class="mt-1 text-caption text-muted">{{ t('inbox.orderForm.saved.repeated') }}</p>
        <p v-if="chip || confirmed || soldShort" class="mt-3 flex flex-wrap justify-center gap-1.5">
          <OrderStatusChip v-if="confirmed" :status="order.status" /><UiChip v-else-if="chip" tone="warn" icon="clock">{{ chip }}</UiChip>
          <UiChip v-if="soldShort" tone="warn">{{ t('powerups.check.sold_without_stock') }}</UiChip>
        </p>
      </section>
      <UiEndPanelSection v-if="next.length" :title="t('inbox.orderForm.saved.nextTitle')">
        <ol class="space-y-2.5">
          <li v-for="n in next" :key="n.what" class="flex gap-2.5">
            <span class="mt-0.5 grid size-5 shrink-0 place-items-center rounded-pill" :class="n.done ? 'bg-success-bg text-success' : 'border border-line-strong text-muted'" aria-hidden="true"><UiIcon :name="n.icon" :size="12" /></span>
            <p class="min-w-0"><span class="font-medium">{{ n.what }}</span><span class="block text-caption text-muted">{{ n.when }}</span></p>
          </li>
        </ol>
      </UiEndPanelSection>
      <UiEndPanelSection :title="t('inbox.orderForm.items')">
        <ul class="divide-y divide-line-soft">
          <li v-for="(l, i) in lines" :key="i" class="flex items-center gap-3 py-2 first:pt-0">
            <ProductPicture size="lg" :src="l.picture" />
            <p class="min-w-0 flex-1"><span class="block truncate font-medium"><bdi>{{ l.title }}</bdi></span><span class="block text-caption text-muted"><template v-if="l.variant"><bdi>{{ l.variant }}</bdi> · </template>{{ t('inbox.orderForm.saved.quantity', { n: num(l.quantity ?? 1) }) }}</span></p>
            <bdi class="shrink-0 font-medium tabular-nums">{{ formatMoney(l.total, locale) }}</bdi>
          </li>
        </ul>
        <p class="flex justify-between gap-3 border-t border-line pt-2 font-semibold"><span>{{ t(paid ? 'inbox.orderForm.saved.paidTotal' : placed.deposit ? 'inbox.orderForm.saved.collectAfter' : 'inbox.orderForm.saved.collect') }}</span><bdi class="tabular-nums">{{ paid ? formatMoney(placed.order.total, locale) : money(collect) }}</bdi></p>
        <p v-if="included" class="text-caption text-muted">{{ included }}</p>
      </UiEndPanelSection>
    </div>
    <footer class="sticky bottom-0 grid shrink-0 grid-cols-2 gap-2 border-t border-line bg-surface px-3 py-2.5">
      <UiButton variant="secondary" size="lg" :to="`/orders/${placed.order.id}`">{{ t('inbox.orderForm.saved.open') }}</UiButton><UiButton size="lg" @click="$emit('close')">{{ t('inbox.orderForm.back') }}</UiButton>
    </footer>
  </div>
</template>
