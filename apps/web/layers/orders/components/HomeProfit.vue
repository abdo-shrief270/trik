<script setup lang="ts">
import { profitKnown } from '../../analytics/utils/reports'

/** Home: this month's real profit (#223). Only where profit is on and for people who may see finance; nothing otherwise. */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { view } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const allowed = computed(() => view('profit') === 'on' && can('profit.finance.read'))
const today = computed(() => todayIn(timeZone.value))

const { data } = useAsyncData(
  () => `home-profit:${session.workspaceId}:${today.value}`,
  async () => {
    if (!allowed.value) return null
    try {
      return (await call(useApi().GET('/analytics/profit', { params: { ...inWorkspace(), query: { from: `${today.value.slice(0, 7)}-01`, to: today.value, by: 'day' } } }))).data ?? null
    } catch {
      return null // a courtesy on this page: the report says what went wrong
    }
  },
  { watch: [allowed, today, () => session.workspaceId] },
)
const profit = computed(() => data.value?.totals.profit ?? 0)
const known = computed(() => !data.value || profitKnown(data.value.totals))
</script>

<template>
  <HomeCard v-if="data" :title="t('home.profit.title')">
    <template v-if="!known">
      <p class="mt-1.5 font-display text-display font-bold text-muted">–</p>
      <p class="text-caption text-muted">{{ t('orders.noCosts') }}</p>
      <NuxtLink v-if="can('profit.costs.manage')" to="/settings/message-costs/products" class="relative mt-1.5 inline-block text-caption font-medium text-indigo hit-44 hover:underline">{{ t('orders.addCosts') }}</NuxtLink>
    </template>
    <template v-else>
      <p class="mt-1.5 font-display text-display font-bold" :class="profit < 0 ? 'text-danger' : 'text-success'"><bdi>{{ formatMoney({ amount: profit, currency: data.currency }, locale) }}</bdi></p>
      <p class="text-caption text-muted">{{ t('home.profit.sub') }}</p>
      <p v-if="data.totals.estimated_orders" class="text-caption text-muted">{{ t('home.profit.estimated', { n: formatNumber(data.totals.estimated_orders, locale) }, data.totals.estimated_orders) }}</p>
    </template>
    <NuxtLink v-if="can('analytics.reports.view')" to="/reports" class="relative mt-1.5 inline-block text-caption font-medium text-indigo hit-44 hover:underline">{{ t('home.profit.open') }}</NuxtLink>
  </HomeCard>
</template>
