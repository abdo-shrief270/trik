<script setup lang="ts">
import type { BoardOrder } from '../composables/useBoard'
import { confirmBlock, waiting, type BandLimits, type Stage } from '../utils/board'
import type { TableColumn } from '../../ui/components/UiTable.vue'

/**
 * The board's orders from tablet width up: a table whose rows open the order's panel; the checkbox column is the
 * bulk selection. Rows carry `data-row-key` for the page's keyboard shortcuts. On a phone the page shows
 * BoardCards instead. An order that is being confirmed keeps its row while the Trik'd chip plays (`playing`).
 */
const props = defineProps<{
  rows: BoardOrder[]
  stage: Stage
  selected: Set<string>
  canConfirm: boolean
  /** May edit orders: sees "Fix address" even without the right to confirm. */
  canUpdate: boolean
  playing: string[]
  current: string | null
  /** The end panel is open beside it: it carries the actions, and the columns get narrower. */
  compact?: boolean
  governorate: (code?: string | null) => string | null
  /** The seller's own risk bands (else 60 and 40). */
  bands?: BandLimits | null
  loading: boolean
  failed: boolean
  hasMore: boolean
  loadingMore: boolean
  total: number | null
}>()
const emit = defineEmits<{ 'update:selected': [Set<string>]; open: [BoardOrder]; confirm: [BoardOrder]; loadMore: [] }>()
const { t, locale } = useI18n()

const actionable = computed(() => (props.canConfirm || props.canUpdate) && ['new', 'awaiting_customer', 'needs_call'].includes(props.stage))
const columns = computed<TableColumn[]>(() => [
  { id: 'order', label: t('board.col.order'), primary: true },
  { id: 'customer', label: t('board.col.customer') },
  { id: 'amount', label: t('board.col.amount'), numeric: true },
  { id: 'risk', label: t('board.col.risk') },
  { id: 'step', label: t('board.col.step') },
  { id: 'waiting', label: t('board.col.waiting'), class: 'whitespace-nowrap' },
  ...(actionable.value && !props.compact ? [{ id: 'actions', label: t('board.col.actions'), hideLabel: true, align: 'end' as const }] : []),
])
const picked = computed({ get: () => [...props.selected], set: (ids: string[]) => emit('update:selected', new Set(ids)) })
const waitTone = { muted: 'text-ink', warning: 'font-medium text-warning', danger: 'font-medium text-danger' } as const
const city = (o: BoardOrder) => [o.address?.area, props.governorate(o.address?.governorate)].filter(Boolean).join(locale.value === 'ar' ? '، ' : ', ') || o.address?.raw || ''
const waited = (o: BoardOrder) => waiting(o.waiting_seconds)
</script>

<template>
  <UiTable
    v-model:selected="picked"
    :caption="t(`board.stage.${stage}`)"
    :columns="columns"
    :rows="rows"
    stack
    :stack-below="720"
    clickable
    :selectable="canConfirm"
    :current="current"
    :row-label="(o) => t('board.rowLabel', { n: orderNo(o.number) })"
    :loading="loading"
    :error="failed"
    :skeleton-rows="8"
    :loaded="rows.length"
    :total="total"
    :has-more="hasMore"
    :loading-more="loadingMore"
    @row-click="emit('open', $event)"
    @load-more="emit('loadMore')"
  >
    <template #head-amount="{ column }">
      {{ column.label }}<UiHelp v-if="!compact" :title="t('help.payment.title')" :text="t('help.payment.body')" :href="helpUrl('board-row', locale)" />
    </template>
    <template #head-risk="{ column }">
      {{ column.label }}<UiHelp v-if="!compact" :title="t('help.risk.title')" :text="t('help.risk.body')" :href="helpUrl('refusal-risk', locale)" />
    </template>
    <template #cell-order="{ row: o }">
      <button type="button" class="relative rounded-chip font-semibold whitespace-nowrap text-indigo hit-44 hover:underline" :aria-label="t('board.openOrder', { n: orderNo(o.number) })" @click.stop="emit('open', o)"><bdi dir="ltr">#{{ orderNo(o.number) }}</bdi></button>
      <span class="text-caption font-normal text-muted stacked:ms-2 unstacked:block">{{ t(`board.source.${o.source ?? 'chat'}`) }}</span>
    </template>
    <template #cell-customer="{ row: o }">
      <span class="flex items-center gap-2.5 stacked:justify-end">
        <UiAvatar :id="o.contact_id" :name="o.customer?.name || '?'" size="sm" class="stacked:hidden" />
        <span class="block min-w-0">
          <span class="block font-medium"><bdi class="inline-block truncate align-bottom" :class="compact ? 'max-w-28' : 'max-w-48'" :dir="o.customer?.name ? 'auto' : 'ltr'">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</bdi></span>
          <span class="block text-caption text-muted"><bdi class="inline-block truncate align-bottom" :class="compact ? 'max-w-28' : 'max-w-48'">{{ city(o) }}</bdi></span>
        </span>
      </span>
    </template>
    <template #cell-amount="{ row: o }">
      <bdi class="font-medium">{{ formatMoney(o.total, locale) }}</bdi>
      <span v-if="o.payment_method === 'prepaid'" class="block text-caption text-success">{{ t('board.prepaid') }}</span>
    </template>
    <template #cell-risk="{ row: o }"><RiskMeter :score="o.risk_score" :words="!compact" :bands="bands" /></template>
    <template #cell-step="{ row: o }"><BoardStep :order="o" :stage="stage" :playing="playing.includes(o.id)" /></template>
    <template #cell-waiting="{ row: o }">
      <span :class="waitTone[waited(o).tone]">{{ waited(o).parts.map((p) => t(`board.unit.${p.unit}`, { n: p.n })).join(' ') }}</span>
    </template>
    <template #cell-actions="{ row: o }">
      <span v-if="playing.includes(o.id)" class="sr-only">{{ t('ui.trikd') }}</span>
      <UiButton v-else-if="o.change_request?.status === 'pending'" size="sm" variant="secondary" class="stacked:w-full" :aria-label="t('board.reviewOne', { n: orderNo(o.number) })" @click.stop="emit('open', o)">{{ t('ops.change.review') }}</UiButton>
      <UiButton v-else-if="o.next_action === 'fix_address' && canUpdate" :to="{ path: `/orders/${o.id}`, query: { edit: 'address' } }" size="sm" variant="secondary" class="stacked:w-full" :aria-label="t('board.fixOne', { n: orderNo(o.number) })">{{ t('orders.fixAddress') }}</UiButton>
      <UiButton v-else-if="canConfirm && (confirmBlock(o) === 'held' || confirmBlock(o) === 'deposit')" size="sm" variant="secondary" class="stacked:w-full" :aria-label="t('board.openOrder', { n: orderNo(o.number) })" @click.stop="emit('open', o)">{{ t('board.open') }}</UiButton>
      <UiButton v-else-if="o.next_action !== 'fix_address' && canConfirm" size="sm" variant="secondary" class="stacked:w-full" :aria-label="t('board.confirmOne', { n: orderNo(o.number) })" @click.stop="emit('confirm', o)">
        <UiIcon name="check" :size="14" />{{ t('board.confirm') }}
      </UiButton>
    </template>
    <template #empty><slot name="empty" /></template>
    <template #error><slot name="error" /></template>
  </UiTable>
</template>
