<script setup lang="ts">
import type { TableColumn } from '../../ui/components/UiTable.vue'
import { feePerDelivery, scoreTone, type ScorecardRow } from '../utils/shipping'

/** S17, the scorecard (#203): how each courier delivers, by place, from the seller's own shipments. */
const props = defineProps<{ name: (provider: string) => string }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const governorates = useGovernorates()
const group = ref<string>('governorate')
const period = ref('90')
const periods = computed(() => [30, 90, 180, 365].map((n) => ({ value: String(n), label: t('shippingPage.lastDays', { n }) })))
const { data, status, error, refresh } = useAsyncData(
  () => `courier-scorecard:${session.workspaceId}:${group.value}:${period.value}`,
  async () => {
    const to = new Date()
    const from = new Date(to.getTime() - (Number(period.value) - 1) * 86_400_000)
    return call(useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { group: group.value as 'courier' | 'governorate' | 'area', from: from.toISOString().slice(0, 10), to: to.toISOString().slice(0, 10) } } }))
  },
  { watch: [group, period, () => session.workspaceId] },
)
const rows = computed(() => (data.value?.data ?? []).map((r: ScorecardRow, i: number) => ({ ...r, id: `${r.provider}:${r.governorate ?? ''}:${r.area ?? ''}:${i}` })))
const columns = computed<TableColumn[]>(() => [
  { id: 'courier', label: t('shippingPage.score.courier'), primary: true },
  ...(group.value === 'courier' ? [] : [{ id: 'place', label: t(group.value === 'area' ? 'shippingPage.score.area' : 'rates.governorate') }]),
  { id: 'shipments', label: t('shippingPage.score.shipments'), numeric: true },
  { id: 'delivered', label: t('ops.delivery.delivered'), numeric: true },
  { id: 'refused', label: t('shippingPage.score.refused'), numeric: true },
  { id: 'days', label: t('shippingPage.score.days'), numeric: true },
  { id: 'attempts', label: t('shippingPage.score.attempts'), numeric: true },
  { id: 'cash', label: t('shippingPage.score.cash'), numeric: true },
  { id: 'fee', label: t('shippingPage.score.fee'), numeric: true },
  { id: 'score', label: t('shippingPage.score.score'), numeric: true },
])
const one = (n: number | null | undefined) => (n == null ? '—' : formatNumber(n, locale.value, { maximumFractionDigits: 1 }))
const pct = (n: number | null | undefined) => (n == null ? '—' : formatPercent(n, locale.value, 0))
const overridden = computed(() => data.value?.meta.suggestions)
const TONE = { ok: 'text-success', warn: 'text-warning', bad: 'text-danger', mute: 'text-muted' }
</script>

<template>
  <SettingsCard id="scorecard" :title="t('shippingPage.score.title')" :description="t('shippingPage.score.sub')">
    <template #actions>
      <UiSegmented v-model="group" size="sm" :label="t('shippingPage.score.by')" :options="[{ value: 'courier', label: t('shippingPage.score.courier') }, { value: 'governorate', label: t('rates.governorate') }, { value: 'area', label: t('shippingPage.score.area') }]" />
      <UiSelect v-model="period" class="w-36" :label="t('reports.period')" hide-label :options="periods" />
    </template>
    <UiTable class="border-0" :caption="t('shippingPage.score.title')" :columns="columns" :rows="rows" stack :stack-below="700" :loading="status === 'pending' && !data" :error="!!error" :skeleton-rows="3">
      <template #cell-courier="{ row }"><bdi class="font-medium">{{ props.name(row.provider) }}</bdi></template>
      <template #cell-place="{ row }"><bdi>{{ row.area || governorates.nameOf(row.governorate) || '—' }}</bdi><span v-if="row.area && row.governorate" class="block text-caption text-muted">{{ governorates.nameOf(row.governorate) }}</span></template>
      <template #cell-shipments="{ row }">{{ formatNumber(row.shipments, locale) }}</template>
      <template #cell-delivered="{ row }">{{ pct(row.delivery_rate) }}</template>
      <template #cell-refused="{ row }">{{ pct(row.refusal_rate) }}</template>
      <template #cell-days="{ row }">{{ one(row.avg_days_to_deliver) }}</template>
      <template #cell-attempts="{ row }">{{ one(row.avg_attempts) }}</template>
      <template #cell-cash="{ row }">{{ row.avg_settlement_days == null ? '—' : t('rates.days', { n: one(row.avg_settlement_days) }, Math.round(row.avg_settlement_days)) }}</template>
      <template #cell-fee="{ row }"><bdi>{{ feePerDelivery(row) === null ? '—' : formatMoney({ amount: feePerDelivery(row)!, currency: 'EGP' }, locale) }}</bdi></template>
      <template #cell-score="{ row }"><span class="font-semibold" :class="TONE[scoreTone(row.score)]">{{ row.score == null ? '—' : formatNumber(Math.round(row.score), locale) }}</span></template>
      <template #empty><UiEmptyState compact :title="t('shippingPage.score.empty')" :body="t('shippingPage.score.emptyBody')" /></template>
      <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
    </UiTable>
    <template #footer>{{ t('shippingPage.score.note') }}<template v-if="overridden?.decided"> {{ t('shippingPage.score.overridden', { rate: pct(overridden.override_rate), n: formatNumber(overridden.overridden, locale), all: formatNumber(overridden.decided, locale) }) }}</template></template>
  </SettingsCard>
</template>
