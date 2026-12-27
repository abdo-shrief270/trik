<script setup lang="ts">
import type { components } from '~/types/api'
import type { ChartPoint } from '~/components/HqBarChart.vue'

/** Trik at a glance (H1): sign-ups, who is active, what is connected, what fails, the days behind it, and the workspaces that need a look. */
type Overview = components['schemas']['AdminOverview']
type Row = components['schemas']['AdminWorkspaceRow']

const { t, locale } = useI18n()
const session = useAdminSession()
const { num } = useWhen()
const w = useFeatureWords()
useHead({ title: () => `${t('nav.overview')} · Trik HQ` })

const canView = computed(() => session.can('platform.workspaces.view'))
const canHealth = computed(() => session.can('platform.maintenance.manage'))
const data = ref<Overview | null>(null)
const failed = ref(false)
const loading = ref(false)
const days = ref('7')
const periods = computed(() => ['7', '14', '30'].map((d) => ({ value: d, label: t('wa.lastDays', { n: d }, Number(d)) })))

let run = 0
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!canView.value) return
  const mine = ++run
  if (!quiet) loading.value = true
  failed.value = false
  try {
    const res = (await adminCall(() => useAdminApi().GET('/admin/overview', { params: { query: { days: Number(days.value) } } }))).data
    if (mine === run) data.value = res
  } catch {
    if (mine === run && !quiet) failed.value = true
  } finally {
    if (mine === run) loading.value = false
  }
}
// the API keeps these numbers for five minutes: no use in asking more often
useLive(['workspaces', 'billing', 'channels'], () => load('quiet'), { gap: 300_000 })
// the workspaces that need a look: the newest few with a reason
const look = ref<Row[] | null>(null)
const lookFailed = ref(false)
async function loadLook(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!canView.value) return
  lookFailed.value = false
  try {
    look.value = (await adminCall(() => useAdminApi().GET('/admin/workspaces', { params: { query: { needs_look: true, per_page: 5 } } }))).data
  } catch {
    if (!quiet) lookFailed.value = true
  }
}
useLive('workspaces', () => loadLook('quiet'), { gap: 15_000 })
const release = ref<string | null>(null)
onMounted(() => {
  load()
  loadLook()
  w.loadPlans()
  if (canHealth.value) adminCall(() => useAdminApi().GET('/admin/operations')).then((r) => (release.value = r.data.release.live)).catch(() => {})
})
watch(days, load)

const total = (rows: { count: number }[] | undefined) => (rows ?? []).reduce((s, r) => s + r.count, 0)
const sent = computed(() => data.value?.messages_24h.sent ?? 0)
const failRatio = computed(() => (sent.value ? (data.value?.messages_24h.failed ?? 0) / sent.value : 0))

const orderSeries = computed(() => [{ id: 'cod', label: t('states.overview.cod'), color: 'bg-indigo' }, { id: 'prepaid', label: t('states.overview.prepaid'), color: 'bg-indigo/30' }])
const orderPoints = computed<ChartPoint[]>(() => (data.value?.orders ?? []).map((d) => ({ day: d.day, values: { cod: d.cod, prepaid: Math.max(0, d.count - d.cod) } })))
// stacked bottom to top: confirmed, cancelled (neutral), needs a call (amber). Green and amber never touch: a red-green
// colour-blind reader can't tell those two apart.
const confirmationSeries = computed(() => [
  { id: 'confirmed', label: t('states.overview.confirmed'), color: 'bg-success' },
  { id: 'cancelled', label: t('states.overview.cancelled'), color: 'bg-dusk' },
  { id: 'escalated', label: t('states.overview.escalated'), color: 'bg-risk-medium' },
])
const confirmationPoints = computed<ChartPoint[]>(() => (data.value?.confirmations ?? []).map((d) => ({ day: d.day, values: { confirmed: d.confirmed, cancelled: d.cancelled, escalated: d.escalated } })))
const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('workspaces.name'), primary: true },
  { id: 'why', label: t('overview.why') },
  { id: 'plan', label: t('billing.plan') },
  { id: 'orders_30d', label: t('workspaces.orders30'), numeric: true },
])
const reasonTone = (r: string) => (r === 'number_quality_low' ? 'bad' : r === 'past_due' ? 'warn' : 'mute')
</script>

<template>
  <UiFrame :title="t('nav.overview')">
    <template #topbar><HqSub>{{ canView ? t('overview.dash.sub') : t('overview.sub') }}</HqSub><div v-if="canView" class="ms-auto"><HqFilter v-model="days" :label="t('wa.period')" :options="periods" sticky end /></div></template>
    <OpsAlertSummary v-if="canHealth" />

    <div class="flex flex-col gap-4 px-gutter py-5">
      <UiProblemState v-if="!canView" kind="permission" />
      <UiErrorState v-else-if="failed && !data" compact :message="t('states.error.overview')" :retrying="loading" @retry="load" />
      <template v-else>
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" :aria-busy="!data || undefined">
          <UiKpi :label="t('overview.dash.signups')" :value="data ? total(data.signups) : null" :hint="t('wa.lastDays', { n: num(data?.days ?? Number(days)) }, data?.days ?? Number(days))" :loading="!data" />
          <UiKpi :label="t('overview.dash.active')" :value="data ? data.active_7d : null" :hint="data ? t('states.overview.ofWorkspaces', { n: num(data.workspaces) }, data.workspaces) : ' '" :loading="!data" />
          <UiKpi :label="t('overview.dash.connected')" :value="data ? `${num(data.numbers_active)} · ${num(data.stores_active)}` : null" :hint="t('overview.dash.now')" :loading="!data" />
          <UiKpi :label="t('overview.dash.failures')" :value="data ? formatPercent(failRatio, locale) : null" :tone="failRatio > 0.05 ? 'danger' : 'default'" :hint="data ? t('states.overview.failuresHint', { failed: num(data.messages_24h.failed), sent: num(sent) }) : ' '" :loading="!data" />
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
          <HqCard :title="t('overview.dash.orders')" :sub="data ? t('overview.dash.ordersHint', { n: num(total(data.orders)), days: t('ui.dateRange.days', { n: num(data.days) }, data.days) }, total(data.orders)) : undefined">
            <HqBarChart v-if="data" :title="t('overview.dash.orders')" :series="orderSeries" :points="orderPoints" :empty-text="t('states.overview.noOrders')" />
            <UiSkeleton v-else class="h-52 w-full" />
          </HqCard>
          <HqCard :title="t('overview.dash.confirmations')">
            <HqBarChart v-if="data" :title="t('overview.dash.confirmations')" :series="confirmationSeries" :points="confirmationPoints" :empty-text="t('states.overview.noConfirmations')" />
            <UiSkeleton v-else class="h-52 w-full" />
          </HqCard>
        </div>

        <div class="grid items-start gap-4 lg:grid-cols-5">
          <div class="flex flex-col gap-4 lg:col-span-3">
            <HqCard :title="t('overview.look')" flush>
              <template #end><NuxtLink to="/workspaces?look=1" class="text-caption font-medium text-indigo hover:underline">{{ t('overview.allWorkspaces') }}</NuxtLink></template>
              <div class="min-w-0">
                <HqTable :caption="t('overview.look')" :columns="columns" :rows="look ?? []" :row-to="(r) => `/workspaces/${r.id}`" :loading="!look && !lookFailed" :error="lookFailed" :skeleton-rows="3" class="md:rounded-none md:border-0">
                  <template #phone="{ row }"><HqRow :to="`/workspaces/${row.id}`" :title="row.name" :lines="[[row.plan && w.plan(row.plan), `${t('workspaces.orders30')}: ${num(row.orders_30d)}`]]"><UiChip v-for="r in row.needs_look" :key="r" :tone="reasonTone(r)">{{ t(`workspaces.look.${r}`) }}</UiChip></HqRow></template>
                  <template #cell-name="{ row }"><bdi>{{ row.name }}</bdi></template>
                  <template #cell-why="{ row }"><span class="inline-flex flex-wrap gap-1"><UiChip v-for="r in row.needs_look" :key="r" :tone="reasonTone(r)">{{ t(`workspaces.look.${r}`) }}</UiChip></span></template>
                  <template #cell-plan="{ row }">{{ row.plan ? w.plan(row.plan) : '–' }}</template>
                  <template #cell-orders_30d="{ row }">{{ num(row.orders_30d) }}</template>
                  <template #empty><UiEmptyState compact variant="done" :title="t('overview.lookNone')" /></template>
                  <template #error><UiErrorState compact :message="t('states.error.list')" @retry="loadLook" /></template>
                </HqTable>
              </div>
            </HqCard>
          </div>
          <div class="flex flex-col gap-4 lg:col-span-2">
            <HqCard :title="t('overview.dash.system')">
              <UiSkeletonRows v-if="!data" shape="lines" :rows="4" />
              <HqFacts v-else>
                <HqFact :label="t('overview.dash.backlog')"><UiChip :tone="data.webhook_backlog > 100 ? 'warn' : 'ok'">{{ num(data.webhook_backlog) }}</UiChip></HqFact>
                <HqFact :label="t('overview.dash.failedJobs')"><UiChip :tone="data.failed_jobs_24h > 0 ? 'warn' : 'ok'">{{ num(data.failed_jobs_24h) }}</UiChip></HqFact>
                <HqFact v-if="release" :label="t('overview.release')"><bdi dir="ltr">{{ release }}</bdi></HqFact>
              </HqFacts>
              <p class="mt-2 text-caption text-muted">{{ t('overview.dash.cached') }}</p>
            </HqCard>
            <HqCard :title="t('overview.dash.messages')">
              <UiSkeletonRows v-if="!data" shape="lines" :rows="3" />
              <template v-else>
                <HqFacts>
                  <HqFact :label="t('overview.dash.sent')" :value="num(data.messages_24h.sent)" /><HqFact :label="t('overview.dash.received')" :value="num(data.messages_24h.received)" />
                  <HqFact :label="t('overview.dash.failed')"><span :class="data.messages_24h.failed ? 'text-danger' : ''">{{ num(data.messages_24h.failed) }}</span></HqFact>
                </HqFacts>
                <h3 class="mt-3 mb-1 text-caption font-semibold text-muted">{{ t('overview.dash.codes') }}</h3>
                <ul v-if="data.failure_codes_24h?.length" class="flex flex-col gap-1.5"><li v-for="c in data.failure_codes_24h" :key="c.code" class="flex justify-between gap-3"><HqCode :value="c.code" /><span class="tabular-nums">{{ num(c.count) }}</span></li></ul>
                <p v-else class="text-muted">{{ t('overview.dash.noFailures') }}</p>
              </template>
            </HqCard>
          </div>
        </div>
      </template>
    </div>
  </UiFrame>
</template>
