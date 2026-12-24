<script setup lang="ts">
import { riskLevel } from '../../inbox/utils/inbox'
import type { NextItem } from '../utils/home'
import { waitParts } from '../utils/home'
import type { ChipTone } from '../../ui/utils/kit'
import type { RouteLocationRaw } from 'vue-router'
import { isCallReason } from '../../confirmations/utils/board'

/**
 * Home's "Do next" rows (W2): who, the order, why it waits, and the one button that deals with it. Confirming plays
 * the signature in place (`playing`); every other button opens the place where the work is done. Rows glide.
 */
const props = defineProps<{ items: NextItem[]; playing: string[]; canConfirm: boolean; canUpdate: boolean; canReply: boolean; callQueue: boolean }>()
const emit = defineEmits<{ confirm: [NextItem]; hold: [string, boolean] }>()
const { t, locale } = useI18n()
const when = useWhen()
const riskLine = useRiskBands()

const TONE: Record<NextItem['kind'], ChipTone> = { rescue: 'bad', review_change: 'info', deposit_paid: 'ok', call: 'mute', fix_address: 'warn', held: 'bad', confirm: 'out', deposit_due: 'warn', reply: 'mute' }
const waited = (s?: number) => waitParts(s).map((p) => t(`board.unit.${p.unit}`, { n: p.n })).join(' ')
const amount = (i: NextItem) => formatMoney(i.deposit, locale.value)

function detail(i: NextItem): string {
  const parts: string[] = []
  if (i.kind === 'reply') parts.push(i.preview ?? '')
  else if (i.kind === 'rescue') parts.push(i.closesAt ? t('home.next.detail.rescueCloses', { at: when(i.closesAt) }) : t('home.next.detail.rescue'))
  else if (i.kind === 'call') parts.push(isCallReason(i.reason) ? t(`board.callReason.${i.reason}`) : '')
  else parts.push(t(`home.next.detail.${i.kind}`, { amount: amount(i) }))
  if (i.total && i.kind !== 'deposit_paid') parts.push(formatMoney(i.total, locale.value))
  if (i.orderId && i.kind !== 'rescue' && i.waiting) parts.push(t('home.next.detail.waiting', { time: waited(i.waiting) }))
  return parts.filter(Boolean).join(' · ')
}

/** The row's button: what it says and where it goes (no `to`: it confirms here). */
function action(i: NextItem): { key: string; to?: RouteLocationRaw; primary?: boolean } {
  const order = `/orders/${i.orderId}`
  const chat = i.conversationId ? { path: '/inbox', query: { c: i.conversationId } } : null
  switch (i.kind) {
    case 'rescue': return { key: 'rescue', to: '/orders/returns' }
    case 'review_change': return { key: 'review', to: order }
    case 'call': return props.callQueue ? { key: 'call', to: '/confirmations/calls' } : { key: 'open', to: order }
    case 'fix_address': return props.canUpdate ? { key: 'fix', to: { path: order, query: { edit: 'address' } } } : { key: 'open', to: order }
    case 'deposit_due': return chat ? { key: 'chat', to: chat } : { key: 'open', to: order }
    case 'reply': return { key: props.canReply ? 'reply' : 'chat', to: chat ?? '/inbox' }
    case 'deposit_paid':
    case 'confirm': return props.canConfirm ? { key: 'confirm', primary: true } : { key: 'open', to: order }
    default: return { key: 'open', to: order }
  }
}
const name = (i: NextItem) => i.name || formatPhone(i.phone)
const label = (i: NextItem) => t('home.next.actFor', { action: t(`home.next.act.${action(i).key}`), name: [name(i), i.number ? `#${orderNo(i.number)}` : ''].filter(Boolean).join(' ') })
</script>

<template>
  <UiListMotion tag="ul" :keys="items.map((i) => i.id)" class="divide-y divide-line-soft">
    <li v-for="i in items" :key="i.id" :data-row-key="i.id" tabindex="-1" class="flex items-center gap-3 bg-surface px-4 py-3" @pointerenter="emit('hold', i.id, true)" @pointerleave="emit('hold', i.id, false)">
      <UiAvatar :id="i.contactId ?? i.id" :name="name(i) || '?'" size="sm" />
      <div class="min-w-0 flex-1">
        <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
          <bdi class="max-w-full truncate font-semibold" :dir="i.name ? 'auto' : 'ltr'">{{ name(i) || t('home.next.kind.rescue') }}</bdi>
          <NuxtLink v-if="i.orderId && i.number" :to="`/orders/${i.orderId}`" class="relative hit-44"><UiChip tone="out"><bdi dir="ltr">#{{ orderNo(i.number) }}</bdi></UiChip></NuxtLink>
          <UiTrikChip :playing="playing.includes(i.id)" :before-tone="TONE[i.kind]"><template #before>{{ t(`home.next.kind.${i.kind}`) }}</template></UiTrikChip>
          <UiChip v-if="riskLevel(i.risk ?? 0, riskLine) === 'high' && !playing.includes(i.id)" tone="bad">{{ t('calls.risk', { n: i.risk }) }}</UiChip>
        </p>
        <p class="mt-0.5 line-clamp-2 text-caption text-muted" dir="auto">{{ detail(i) }}</p>
      </div>
      <template v-if="!playing.includes(i.id)">
        <UiButton v-if="action(i).to" :to="action(i).to" size="sm" variant="secondary" class="shrink-0" :aria-label="label(i)">{{ t(`home.next.act.${action(i).key}`) }}</UiButton>
        <UiButton v-else size="sm" class="shrink-0" :aria-label="label(i)" @click="emit('confirm', i)">{{ t(`home.next.act.${action(i).key}`) }}</UiButton>
      </template>
    </li>
  </UiListMotion>
</template>
