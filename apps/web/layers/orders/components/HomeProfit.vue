<script setup lang="ts">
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
</script>

<template>
  <HomeCard v-if="data" :title="t('home.profit.title')">
    <p class="mt-1.5 font-display text-display font-bold" :class="profit < 0 ? 'text-danger' : 'text-success'"><bdi>{{ formatMoney({ amount: profit, currency: data.currency }, locale) }}</bdi></p>
    <p class="text-caption text-muted">{{ t('home.profit.sub') }}</p>
    <p v-if="data.totals.estimated_orders" class="text-caption text-muted">{{ t('home.profit.estimated', { n: formatNumber(data.totals.estimated_orders, locale) }) }}</p>
    <NuxtLink v-if="can('analytics.reports.view')" to="/reports" class="relative mt-1.5 inline-block text-caption font-medium text-indigo hit-44 hover:underline">{{ t('home.profit.open') }}</NuxtLink>
  </HomeCard>
</template>
