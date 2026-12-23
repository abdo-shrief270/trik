<script setup lang="ts">
import { PAYMENT_TONE, type ConversationPayment } from '../utils/orders'

/** A payment the customer was asked for (W1): a link or a transfer, how much, and the state it is in now. Never the link itself. */
const props = defineProps<{ payment: ConversationPayment }>()
const { t, locale } = useI18n()
const PROVIDER: Record<string, string> = { paymob: 'Paymob', fawry: 'Fawry', kashier: 'Kashier' }
const label = computed(() => {
  const p = props.payment
  if (p.method === 'transfer') return t('inbox.payment.transfer')
  const key = p.purpose === 'deposit' ? 'inbox.payment.depositLink' : 'inbox.payment.link'
  const provider = p.provider ? PROVIDER[p.provider] : undefined
  return provider ? t(`${key}By`, { provider: isolate(provider) }) : t(key)
})
const status = computed(() => (props.payment.status === 'waived' ? t('inbox.payment.waived') : t(`inbox.pay.status.${props.payment.status}`)))
</script>

<template>
  <NuxtLink :to="`/orders/${payment.order_id}`" class="inline-flex max-w-full flex-wrap items-center gap-x-2 gap-y-1 rounded-control border border-line bg-surface px-3 py-1.5 text-caption transition-colors duration-fast hover:bg-surface-hover" data-payment-card>
    <UiIcon name="card" :size="15" class="shrink-0 text-muted" />
    <span class="min-w-0 text-muted">{{ label }}</span>
    <bdi class="font-semibold">{{ formatMoney(payment.amount, locale) }}</bdi>
    <UiChip :tone="PAYMENT_TONE[payment.status] ?? 'mute'">{{ status }}</UiChip>
  </NuxtLink>
</template>
