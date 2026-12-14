<script setup lang="ts">
import type { BoardOrder } from '../composables/useBoard'
import { waiting, type Stage } from '../utils/board'
import { riskLevel } from '../../inbox/utils/inbox'
import type { TableColumn } from '../../ui/components/UiTable.vue'

/**
 * The board's orders: a table from `md` (sticky header, the list scrolls inside it), one card per order on phones.
 * A row opens the order's drawer; the checkbox column is the bulk selection.
 */
const props = defineProps<{
  rows: BoardOrder[]
  stage: Stage
  selected: Set<string>
  canConfirm: boolean
  busy: string | null
  governorate: (code?: string | null) => string | null
  loading: boolean
  failed: boolean
  hasMore: boolean
  loadingMore: boolean
}>()
const emit = defineEmits<{ 'update:selected': [Set<string>]; open: [BoardOrder]; confirm: [BoardOrder]; loadMore: [] }>()
const { t, locale } = useI18n()

const actionable = computed(() => props.canConfirm && ['new', 'awaiting_customer', 'needs_call'].includes(props.stage))
const columns = computed<TableColumn[]>(() => [
  { id: 'order', label: t('board.col.order'), primary: true },
  { id: 'customer', label: t('board.col.customer') },
  { id: 'amount', label: t('board.col.amount'), numeric: true },
  { id: 'risk', label: t('board.col.risk') },
  { id: 'step', label: t('board.col.step') },
  ...(actionable.value ? [{ id: 'actions', label: t('board.col.actions'), hideLabel: true, align: 'end' as const, class: 'max-md:[&>span]:w-full max-md:pt-3' }] : []),
])
const picked = computed({ get: () => [...props.selected], set: (ids: string[]) => emit('update:selected', new Set(ids)) })

const riskBar = { high: 'bg-danger', medium: 'bg-risk-medium', low: 'bg-success' } as const
const waitTone = { muted: 'text-muted', warning: 'font-semibold text-warning', danger: 'font-semibold text-danger' } as const

function step(o: BoardOrder): { text: string; tone: 'warning' | 'danger' | 'ink' | 'info' } {
  if (o.next_action === 'fix_address') return { text: t('orders.needsFix'), tone: 'warning' }
  if (props.stage === 'needs_call') return { text: o.needs_call?.reason ? t(`board.callReason.${o.needs_call.reason}`, o.needs_call.reason) : t('board.stage.needs_call'), tone: 'danger' }
  return { text: t(`order.status.${o.status}`), tone: o.status === 'confirmed' ? 'ink' : 'info' }
}
const city = (o: BoardOrder) => props.governorate(o.address?.governorate) ?? o.address?.area ?? o.address?.raw ?? ''
const waited = (o: BoardOrder) => waiting(o.waiting_seconds)
</script>

<template>
  <UiTable
    v-model:selected="picked"
    :caption="t(`board.stage.${stage}`)"
    :columns="columns"
    :rows="rows"
    stack
    sticky
    clickable
    :selectable="canConfirm"
    :row-label="(o) => t('board.rowLabel', { n: orderNo(o.number) })"
    :loading="loading"
    :error="failed"
    :skeleton-rows="8"
    :loaded="rows.length"
    :has-more="hasMore"
    :loading-more="loadingMore"
    @row-click="emit('open', $event)"
    @load-more="emit('loadMore')"
  >
    <template #cell-order="{ row: o }">
      <button type="button" class="relative rounded-sm font-semibold text-indigo hit-44 hover:underline" :aria-label="t('board.openOrder', { n: orderNo(o.number) })" @click="emit('open', o)"><bdi dir="ltr">#{{ orderNo(o.number) }}</bdi></button>
      <span class="text-caption font-normal text-muted max-md:ms-2 md:block">{{ t(`board.source.${o.source ?? 'chat'}`) }}</span>
    </template>
    <template #cell-customer="{ row: o }">
      <span class="flex items-center gap-2.5 max-md:justify-end">
        <UiAvatar :id="o.contact_id" :name="o.customer?.name || '?'" size="sm" class="max-md:hidden" />
        <span class="block min-w-0">
          <span class="block truncate font-medium" :dir="o.customer?.name ? 'auto' : 'ltr'">{{ o.customer?.name || formatPhone(o.customer?.phone) }}</span>
          <span class="block truncate text-caption text-muted" dir="auto">{{ city(o) }}</span>
        </span>
      </span>
    </template>
    <template #cell-amount="{ row: o }">
      <bdi class="font-medium">{{ formatMoney(o.total, locale) }}</bdi>
      <span v-if="o.payment_method === 'prepaid'" class="block text-caption text-success">{{ t('board.prepaid') }}</span>
    </template>
    <template #cell-risk="{ row: o }">
      <span v-if="o.risk_score !== null && o.risk_score !== undefined" class="inline-flex items-center gap-2">
        <span class="font-semibold tabular-nums md:w-7">{{ o.risk_score }}</span>
        <span class="h-1.5 w-12 overflow-hidden rounded-chip bg-line" aria-hidden="true"><span class="block h-full rounded-chip" :class="riskBar[riskLevel(o.risk_score)]" :style="{ width: `${o.risk_score}%` }" /></span>
        <span class="text-caption text-muted">{{ t(`board.risk.${riskLevel(o.risk_score)}`) }}</span>
      </span>
      <span v-else class="text-muted">—</span>
    </template>
    <template #cell-step="{ row: o }">
      <UiBadge :tone="step(o).tone"><BrandMark v-if="step(o).tone === 'ink'" tone="ink" :size="18" />{{ step(o).text }}</UiBadge>
      <span class="mt-1 block text-caption whitespace-nowrap" :class="waitTone[waited(o).tone]">
        <UiIcon name="clock" :size="12" class="me-1 inline-block align-[-1px]" :label="t('board.col.waiting')" />{{ waited(o).parts.map((p) => t(`board.unit.${p.unit}`, { n: p.n })).join(' ') }}
      </span>
    </template>
    <template #cell-actions="{ row: o }">
      <UiButton
        v-if="o.next_action !== 'fix_address'"
        size="sm"
        variant="secondary"
        class="max-md:w-full"
        :loading="busy === o.id"
        :aria-label="t('board.confirmOne', { n: orderNo(o.number) })"
        @click="emit('confirm', o)"
      >
        <UiIcon name="check" :size="16" />{{ t('board.confirm') }}
      </UiButton>
      <UiButton v-else :to="`/orders/${o.id}`" size="sm" variant="secondary" class="max-md:w-full" :aria-label="t('board.fixOne', { n: orderNo(o.number) })">{{ t('orders.fixAddress') }}</UiButton>
    </template>
    <template #empty><slot name="empty" /></template>
    <template #error><slot name="error" /></template>
  </UiTable>
</template>
