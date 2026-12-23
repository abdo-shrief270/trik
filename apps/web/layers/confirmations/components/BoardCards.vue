<script setup lang="ts">
import type { BoardOrder } from '../composables/useBoard'
import { riskLevel } from '../../inbox/utils/inbox'
import { confirmBlock, waiting, type BandLimits, type Stage } from '../utils/board'
import { canCancel, canResendConfirmation } from '../../orders/utils/ops'

/**
 * The board on a phone (W3-M): one row per order with its checkbox, amount, how long it has waited, its chips and
 * Confirm. Rows glide when one leaves; a row being confirmed keeps its place while the Trik'd chip plays, and stays
 * while a finger or the pointer is on it. Its own component, so typing in a filter does not redraw the list.
 */
const props = defineProps<{
  rows: BoardOrder[]
  stage: Stage
  selected: Set<string>
  canConfirm: boolean
  canUpdate: boolean
  playing: string[]
  governorate: (code?: string | null) => string | null
  /** The seller's own risk bands (else 60 and 40). */
  bands?: BandLimits | null
  hasMore: boolean
  loadingMore: boolean
  total: number | null
}>()
const emit = defineEmits<{ toggle: [string]; open: [BoardOrder]; confirm: [BoardOrder]; cancel: [BoardOrder]; resend: [BoardOrder]; hold: [string, boolean]; loadMore: [] }>()
const { t, locale } = useI18n()

const actionable = computed(() => ['new', 'awaiting_customer', 'needs_call'].includes(props.stage))
const RISK_TONE = { high: 'bad', medium: 'warn', low: 'mute' } as const
const waitTone = { muted: 'text-muted', warning: 'font-medium text-warning', danger: 'font-medium text-danger' } as const
const city = (o: BoardOrder) => [o.address?.area, props.governorate(o.address?.governorate)].filter(Boolean).join(locale.value === 'ar' ? '، ' : ', ') || o.address?.raw || ''
const waited = (o: BoardOrder) => waiting(o.waiting_seconds)
</script>

<template>
  <div>
    <UiListMotion tag="ul" :keys="rows.map((o) => o.id)" class="divide-y divide-line-soft border-y border-line-soft">
      <li
        v-for="o in rows"
        :key="o.id"
        :data-row-key="o.id"
        class="flex gap-3 px-gutter py-3 transition-colors duration-fast"
        :class="selected.has(o.id) ? 'bg-surface-selected' : 'bg-surface'"
        @pointerenter="emit('hold', o.id, true)"
        @pointerleave="emit('hold', o.id, false)"
      >
        <UiCheckbox v-if="canConfirm" class="mt-0.5" :model-value="selected.has(o.id)" :label="t('board.rowLabel', { n: orderNo(o.number) })" hide-label @update:model-value="emit('toggle', o.id)" />
        <div class="min-w-0 flex-1">
          <div class="flex items-baseline justify-between gap-3">
            <button type="button" class="relative flex min-w-0 gap-1.5 text-start font-medium hit-44" :aria-label="t('board.openOrder', { n: orderNo(o.number) })" @click="emit('open', o)">
              <bdi class="min-w-0 truncate" :dir="o.customer?.name ? 'auto' : 'ltr'">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi>
              <bdi dir="ltr" class="shrink-0 font-semibold text-indigo">#{{ orderNo(o.number) }}</bdi>
            </button>
            <bdi class="shrink-0 font-semibold">{{ formatMoney(o.total, locale) }}</bdi>
          </div>
          <div class="flex items-baseline justify-between gap-3 text-caption text-muted">
            <span class="min-w-0 truncate"><bdi>{{ city(o) }}</bdi><template v-if="city(o)"> · </template>{{ t(`board.source.${o.source ?? 'chat'}`) }}</span>
            <span class="inline-flex shrink-0 items-center gap-1" :class="waitTone[waited(o).tone]"><UiIcon name="clock" :size="12" :label="t('board.col.waiting')" />{{ waited(o).parts.map((p) => t(`board.unit.${p.unit}`, { n: p.n })).join(' ') }}</span>
          </div>
          <div class="mt-2 flex items-end justify-between gap-2">
            <span class="flex min-w-0 flex-wrap items-center gap-1">
              <UiChip v-if="o.risk_score !== null && o.risk_score !== undefined && !playing.includes(o.id)" :tone="RISK_TONE[riskLevel(o.risk_score, bands)]">{{ t('calls.risk', { n: o.risk_score }) }}</UiChip>
              <BoardStep :order="o" :stage="stage" :playing="playing.includes(o.id)" />
            </span>
            <span v-if="!playing.includes(o.id)" class="flex shrink-0 items-center gap-1.5">
              <template v-if="actionable">
                <UiButton v-if="o.change_request?.status === 'pending'" variant="secondary" :aria-label="t('board.reviewOne', { n: orderNo(o.number) })" @click="emit('open', o)">{{ t('ops.change.review') }}</UiButton>
                <UiButton v-else-if="o.next_action === 'fix_address' && canUpdate" variant="secondary" :to="{ path: `/orders/${o.id}`, query: { edit: 'address' } }" :aria-label="t('board.fixOne', { n: orderNo(o.number) })">{{ t('orders.fixAddress') }}</UiButton>
                <UiButton v-else-if="canConfirm && (confirmBlock(o) === 'held' || confirmBlock(o) === 'deposit')" variant="secondary" :aria-label="t('board.openOrder', { n: orderNo(o.number) })" @click="emit('open', o)">{{ t('board.open') }}</UiButton>
                <UiButton v-else-if="o.next_action !== 'fix_address' && canConfirm" variant="secondary" :aria-label="t('board.confirmOne', { n: orderNo(o.number) })" @click="emit('confirm', o)"><UiIcon name="check" :size="16" />{{ t('board.confirm') }}</UiButton>
              </template>
              <UiMenu :label="t('board.moreFor', { n: orderNo(o.number) })" placement="end" width="w-56">
                <template #trigger="{ toggle, attrs }"><UiButton icon="more" :label="t('board.moreFor', { n: orderNo(o.number) })" variant="secondary" v-bind="attrs" @click="toggle" /></template>
                <template #default="{ close }">
                  <UiMenuItem icon="orders" :to="`/orders/${o.id}`">{{ t('orders.openPage') }}</UiMenuItem>
                  <UiMenuItem v-if="o.conversation_id" icon="chat" :to="{ path: '/inbox', query: { c: o.conversation_id } }">{{ t('board.openChat') }}</UiMenuItem>
                  <UiMenuItem v-if="canConfirm && canResendConfirmation(o)" icon="send" @click="close(); emit('resend', o)">{{ t('ops.next.resend') }}</UiMenuItem>
                  <template v-if="canConfirm && canCancel(o)">
                    <UiMenuDivider />
                    <UiMenuItem icon="x" tone="danger" @click="close(); emit('cancel', o)">{{ t('order.cancel') }}</UiMenuItem>
                  </template>
                </template>
              </UiMenu>
            </span>
          </div>
        </div>
      </li>
    </UiListMotion>
    <div class="px-gutter py-2.5"><UiPagination :loaded="rows.length" :total="total" :has-more="hasMore" :loading="loadingMore" @load-more="emit('loadMore')" /></div>
  </div>
</template>
