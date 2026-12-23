<script setup lang="ts">
import type { SettingsColumn } from '../../settings/utils/phoneTable'
import { annualDiscount, canChoose, money, planChange, planLabel, planPrice, type Interval, type Plan, type Subscription } from '../utils/billing'

/** S7: the plans this workspace can choose, compared in a table; choosing one opens the change page (S33). */
const props = defineProps<{ sub: Subscription; plans: Plan[]; canManage: boolean; loading: boolean; failed: boolean }>()
defineEmits<{ retry: [] }>()
const { t, locale } = useI18n()
const interval = ref<Interval>(props.sub.status === 'trialing' ? 'month' : props.sub.interval)
const discount = computed(() => annualDiscount(props.plans))
const n = (v: number) => formatNumber(v, locale.value)
const intervals = computed(() => [
  { value: 'month', label: t('billing.plans.monthly') },
  { value: 'year', label: discount.value ? t('billing.plans.annualSave', { n: n(discount.value) }) : t('billing.plans.annual') },
])
const rows = computed(() => props.plans.map((p) => ({ ...p, id: p.key, change: planChange(props.sub, p, interval.value) })))
const mine = (c: string) => c === 'current' || c === 'keep'
const columns = computed<SettingsColumn[]>(() => [
  { id: 'plan', label: t('billing.plans.confirm.plan'), primary: true },
  { id: 'price', phone: 'end', label: t(interval.value === 'year' ? 'settingsUi.billing.priceYear' : 'settingsUi.billing.priceMonth'), numeric: true },
  { id: 'orders', phone: 'line', phoneLabel: true, label: t('billing.usage.orders'), numeric: true },
  { id: 'extra', phone: 'line', phoneLabel: true, label: t('settingsUi.billing.extra'), numeric: true },
  { id: 'seats', phone: 'line', phoneLabel: true, label: t('settingsUi.billing.seats'), numeric: true },
  { id: 'numbers', phone: 'line', phoneLabel: true, label: t('settingsUi.billing.numbers'), numeric: true },
  { id: 'campaigns', phone: 'line', phoneLabel: true, label: t('settingsUi.billing.campaigns'), numeric: true },
  { id: 'actions', phone: 'foot', label: t('settingsUi.actions'), hideLabel: true, align: 'end', class: 'w-px whitespace-nowrap' },
])
</script>

<template>
  <SettingsCard id="plans" :title="t('billing.plans.title')">
    <template #actions><UiHelp :title="t('help.billingPlans.title')" :text="t('help.billingPlans.body')" :href="helpUrl('billing-plans', locale)" /><UiSegmented v-if="plans.length" v-model="interval" size="sm" :label="t('billing.plans.intervalLabel')" :options="intervals" /></template>
    <SettingsTable :caption="t('billing.plans.title')" :columns="columns" :rows="rows" :stack-below="700" :loading="loading" :error="failed" :skeleton-rows="3" :current="rows.find((r) => mine(r.change))?.key">
      <template #cell-plan="{ row }"><span class="inline-flex flex-wrap items-center gap-1.5 font-medium"><bdi>{{ planLabel(row, locale) }}</bdi><UiChip v-if="mine(row.change)" tone="info">{{ t('billing.plans.current') }}</UiChip><UiChip v-else-if="row.change === 'pending'" tone="warn">{{ t('billing.plans.pending') }}</UiChip></span></template>
      <template #cell-price="{ row }"><bdi>{{ money(planPrice(row, interval), locale, row.currency) }}</bdi></template>
      <template #cell-orders="{ row }">{{ n(row.included_orders) }}</template>
      <template #cell-extra="{ row }"><bdi>{{ money(row.overage_price, locale, row.currency) }}</bdi></template>
      <template #cell-seats="{ row }">{{ n(row.seats) }}</template>
      <template #cell-numbers="{ row }">{{ n(row.numbers) }}</template>
      <template #cell-campaigns="{ row }">{{ n(row.daily_broadcast_limit) }}</template>
      <template #cell-actions="{ row }">
        <UiButton v-if="canManage && canChoose(row.change, sub.status)" size="sm" variant="secondary" :aria-label="`${t(`billing.plans.action.${row.change}`)} · ${planLabel(row, locale)}`" :to="{ path: '/settings/billing/plan', query: { plan: row.key, interval } }">{{ t(`billing.plans.action.${row.change}`) }}</UiButton>
        <span v-else-if="mine(row.change) && sub.status === 'active'" class="text-caption text-muted">{{ t(sub.cancel_at_period_end ? 'settingsUi.billing.ends' : 'settingsUi.billing.renews', { date: formatDate(sub.term_ends_at, locale, 'short') }) }}</span>
        <span v-else />
      </template>
      <template #error><UiErrorState compact :message="t('billing.plans.failed')" @retry="$emit('retry')" /></template>
    </SettingsTable>
    <template #footer>{{ t('billing.plans.sub') }} {{ t('billing.plans.proration') }}</template>
  </SettingsCard>
</template>
