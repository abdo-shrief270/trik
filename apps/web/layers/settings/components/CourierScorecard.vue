<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import { feePerDelivery, scoreTone, type ScorecardRow } from '../utils/shipping'

/** S17, the scorecard (#203): how each courier delivers, by place, from the seller's own shipments. */
const props = defineProps<{ name: (provider: string) => string }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const governorates = useGovernorates()
const { timeZone, currency: shopCurrency } = useWorkspaceSettings()
const group = ref<string>('governorate')
const period = ref('90')
const periods = computed(() => [30, 90, 180, 365].map((n) => ({ value: String(n), label: t('shippingPage.lastDays', { n }) })))
const { data, status, error, refresh } = useAsyncData(
  () => `courier-scorecard:${session.workspaceId}:${group.value}:${period.value}:${timeZone.value}`,
  async () => {
    const to = todayIn(timeZone.value) // the shop's days, as the API counts them
    const from = addDays(to, 1 - Number(period.value))
    return call(useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { group: group.value as 'courier' | 'governorate' | 'area', from, to } } }))
  },
  { watch: [group, period, timeZone, () => session.workspaceId] },
)
const rows = computed(() => (data.value?.data ?? []).map((r: ScorecardRow, i: number) => ({ ...r, id: `${r.provider}:${r.governorate ?? ''}:${r.area ?? ''}:${i}` })))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'courier', label: t('shippingPage.score.courier'), primary: true },
  ...(group.value === 'courier' ? [] : [{ id: 'place', phone: 'chip' as const, label: t(group.value === 'area' ? 'shippingPage.score.area' : 'rates.governorate') }]),
  { id: 'shipments', label: t('shippingPage.score.shipments'), numeric: true },
  { id: 'delivered', label: t('ops.delivery.delivered'), numeric: true },
  { id: 'refused', label: t('shippingPage.score.refused'), numeric: true },
  { id: 'days', label: t('shippingPage.score.days'), numeric: true },
  { id: 'attempts', label: t('shippingPage.score.attempts'), numeric: true },
  { id: 'cash', label: t('shippingPage.score.cash'), numeric: true },
  { id: 'fee', label: t('shippingPage.score.fee'), numeric: true },
  { id: 'score', phone: 'end', label: t('shippingPage.score.score'), numeric: true },
])
/** The fee of a delivery in the shop's currency, then in any other a courier settled in: never added. */
const fees = (row: ScorecardRow) => [
  { currency: row.currency ?? data.value?.meta.currency ?? shopCurrency.value, fees: row.fees }, ...(row.other_currencies ?? []),
].flatMap((c) => { const amount = feePerDelivery({ ...row, fees: c.fees }); return amount === null ? [] : [formatMoney({ amount, currency: c.currency }, locale.value)] })
const one = (n: number | null | undefined) => (n == null ? '—' : formatNumber(n, locale.value, { maximumFractionDigits: 1 }))
const pct = (n: number | null | undefined) => (n == null ? '—' : formatPercent(n, locale.value, 0))
const overridden = computed(() => data.value?.meta.suggestions)
const TONE = { ok: 'text-success', warn: 'text-warning', bad: 'text-danger', mute: 'text-muted' }
</script>

<template>
  <SettingsCard id="scorecard" :title="t('shippingPage.score.title')" :description="t('shippingPage.score.sub')">
    <template #actions>
      <UiSegmented v-model="group" size="sm" :label="t('shippingPage.score.by')" :options="[{ value: 'courier', label: t('shippingPage.score.courier') }, { value: 'governorate', label: t('rates.governorate') }, { value: 'area', label: t('shippingPage.score.area') }]" />
      <UiSelect v-model="period" class="w-36" :label="t('reports.periodLabel')" hide-label :options="periods" />
    </template>
    <SettingsTable :caption="t('shippingPage.score.title')" :columns="columns" :rows="rows" :stack-below="700" :loading="status === 'pending' && !data" :error="!!error" :skeleton-rows="3">
      <template #cell-courier="{ row }"><bdi class="font-medium">{{ props.name(row.provider) }}</bdi></template>
      <template #cell-place="{ row }"><bdi>{{ row.area || governorates.nameOf(row.governorate) || '—' }}</bdi><span v-if="row.area && row.governorate" class="block text-caption text-muted">{{ governorates.nameOf(row.governorate) }}</span></template>
      <template #cell-shipments="{ row }">{{ formatNumber(row.shipments, locale) }}</template>
      <template #cell-delivered="{ row }">{{ pct(row.delivery_rate) }}</template>
      <template #cell-refused="{ row }">{{ pct(row.refusal_rate) }}</template>
      <template #cell-days="{ row }">{{ one(row.avg_days_to_deliver) }}</template>
      <template #cell-attempts="{ row }">{{ one(row.avg_attempts) }}</template>
      <template #cell-cash="{ row }">{{ row.avg_settlement_days == null ? '—' : dayCount(t, row.avg_settlement_days, locale) }}</template>
      <template #cell-fee="{ row }"><template v-if="!fees(row).length">—</template><bdi v-for="f in fees(row)" :key="f" class="block">{{ f }}</bdi></template>
      <template #cell-score="{ row }"><span class="font-semibold" :class="TONE[scoreTone(row.score)]">{{ row.score == null ? '—' : formatNumber(Math.round(row.score), locale) }}</span></template>
      <template #empty><UiEmptyState compact :title="t('shippingPage.score.empty')" :body="t('shippingPage.score.emptyBody')" /></template>
      <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
    </SettingsTable>
    <template #footer>{{ t('shippingPage.score.note') }}<template v-if="overridden?.decided"> {{ t('shippingPage.score.overridden', { rate: pct(overridden.override_rate), n: formatNumber(overridden.overridden, locale), all: formatNumber(overridden.decided, locale) }) }}</template></template>
  </SettingsCard>
</template>
