<script setup lang="ts">
import type { components } from '~/types/api'
import type { ChartPoint } from '~/components/HqBarChart.vue'

type Overview = components['schemas']['AdminOverview']

const { t, te, locale } = useI18n()
const session = useAdminSession()
useHead({ title: () => `${t('nav.overview')} · Trik admin` })

const canView = computed(() => session.can('platform.workspaces.view'))
const canHealth = computed(() => session.can('platform.maintenance.manage'))
const data = ref<Overview | null>(null)
const failed = ref(false)
const loading = ref(false)

async function load() {
  if (!canView.value) return
  loading.value = true
  failed.value = false
  try {
    data.value = (await adminCall(() => useAdminApi().GET('/admin/overview', { params: { query: { days: 14 } } }))).data
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

const num = (n: number | undefined | null) => formatNumber(n ?? 0, locale.value)
const total = (rows: { count: number }[] | undefined) => (rows ?? []).reduce((s, r) => s + r.count, 0)
const sent = computed(() => data.value?.messages_24h.sent ?? 0)
const failRatio = computed(() => (sent.value ? (data.value?.messages_24h.failed ?? 0) / sent.value : 0))

const orderSeries = computed(() => [{ id: 'count', label: t('states.overview.ordersSeries'), color: 'bg-indigo' }])
const orderPoints = computed<ChartPoint[]>(() => (data.value?.orders ?? []).map((d) => ({ day: d.day, values: { count: d.count } })))
// stacked bottom to top: confirmed (green on a light card: lime is for ink only), cancelled (neutral), needs a call
// (amber). Green and amber never touch: a red-green colour-blind reader can't tell those two apart.
const confirmationSeries = computed(() => [
  { id: 'confirmed', label: t('states.overview.confirmed'), color: 'bg-success' },
  { id: 'cancelled', label: t('states.overview.cancelled'), color: 'bg-dusk' },
  { id: 'escalated', label: t('states.overview.escalated'), color: 'bg-risk-medium' },
])
const confirmationPoints = computed<ChartPoint[]>(() => (data.value?.confirmations ?? []).map((d) => ({ day: d.day, values: { confirmed: d.confirmed, cancelled: d.cancelled, escalated: d.escalated } })))

// "Your access": the role in words; the permission list opens on request, in plain language (the slug beside it)
const showPermissions = ref(false)
const permissions = computed(() => permissionGroups(session.staff.value?.permissions))
const permissionCount = computed(() => session.staff.value?.permissions?.length ?? 0)
const permissionLabel = (line: { slug: string; key: string }) => (line.key && te(`shell.permissions.${line.key}`) ? t(`shell.permissions.${line.key}`) : line.slug)
const areaLabel = (area: string) => (te(`shell.areas.${area}`) ? t(`shell.areas.${area}`) : area)
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('overview.hello', { name: session.staff.value?.name ?? '' })" :subtitle="canView ? t('overview.dash.sub') : t('overview.sub')" />

    <div class="flex flex-col gap-4">
      <OpsAlertSummary v-if="canHealth" />

      <UiCard v-if="failed && !data">
        <UiErrorState compact :message="t('states.error.overview')" :retrying="loading" @retry="load" />
      </UiCard>

      <template v-else-if="canView">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4" :aria-busy="!data || undefined">
          <UiStat :label="t('overview.dash.signups')" :value="data ? total(data.signups) : null" :loading="!data" />
          <UiStat :label="t('overview.dash.active')" :value="data ? data.active_7d : null" :hint="data ? t('states.overview.ofWorkspaces', { n: num(data.workspaces) }) : undefined" :loading="!data" />
          <UiStat :label="t('overview.dash.connected')" :value="data ? `${num(data.numbers_active)} · ${num(data.stores_active)}` : null" :loading="!data" />
          <UiStat :label="t('overview.dash.failures')" :value="data ? formatPercent(failRatio, locale) : null" :tone="failRatio > 0.05 ? 'danger' : 'default'" :hint="data ? t('states.overview.failuresHint', { failed: num(data.messages_24h.failed), sent: num(sent) }) : undefined" :loading="!data" />
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
          <UiCard :title="t('overview.dash.orders')" :description="data ? t('overview.dash.ordersHint', { n: num(total(data.orders)), days: num(data.days) }) : undefined">
            <HqBarChart v-if="data" :title="t('overview.dash.orders')" :series="orderSeries" :points="orderPoints" :empty-text="t('states.overview.noOrders')" />
            <UiSkeleton v-else class="h-52 w-full" />
          </UiCard>
          <UiCard :title="t('overview.dash.confirmations')" :description="t('states.overview.confirmationsSub')">
            <HqBarChart v-if="data" :title="t('overview.dash.confirmations')" :series="confirmationSeries" :points="confirmationPoints" :empty-text="t('states.overview.noConfirmations')" />
            <UiSkeleton v-else class="h-52 w-full" />
          </UiCard>
        </div>

        <div class="grid gap-4 lg:grid-cols-3">
          <UiCard :title="t('overview.dash.messages')">
            <dl v-if="data" class="grid grid-cols-3 gap-2 text-center">
              <div><dt class="text-caption text-muted">{{ t('overview.dash.sent') }}</dt><dd class="font-display text-h2 font-bold tabular-nums">{{ num(data.messages_24h.sent) }}</dd></div>
              <div><dt class="text-caption text-muted">{{ t('overview.dash.received') }}</dt><dd class="font-display text-h2 font-bold tabular-nums">{{ num(data.messages_24h.received) }}</dd></div>
              <div><dt class="text-caption text-muted">{{ t('overview.dash.failed') }}</dt><dd class="font-display text-h2 font-bold tabular-nums" :class="data.messages_24h.failed ? 'text-danger' : ''">{{ num(data.messages_24h.failed) }}</dd></div>
            </dl>
            <UiSkeleton v-else class="h-12 w-full" />
          </UiCard>
          <UiCard :title="t('overview.dash.codes')">
            <UiSkeleton v-if="!data" class="h-12 w-full" />
            <ul v-else-if="data.failure_codes_24h?.length" class="flex flex-col gap-1.5 text-sm">
              <li v-for="c in data.failure_codes_24h" :key="c.code" class="flex justify-between gap-3"><span class="min-w-0 font-mono break-all" dir="ltr">{{ c.code }}</span><span class="tabular-nums">{{ num(c.count) }}</span></li>
            </ul>
            <p v-else class="text-sm text-muted">{{ t('overview.dash.noFailures') }}</p>
          </UiCard>
          <UiCard :title="t('overview.dash.system')">
            <UiSkeleton v-if="!data" class="h-12 w-full" />
            <template v-else>
              <ul class="flex flex-col gap-2 text-sm">
                <li class="flex items-center justify-between gap-3"><span>{{ t('overview.dash.backlog') }}</span><UiBadge :tone="(data.webhook_backlog ?? 0) > 100 ? 'warning' : 'success'">{{ num(data.webhook_backlog) }}</UiBadge></li>
                <li class="flex items-center justify-between gap-3"><span>{{ t('overview.dash.failedJobs') }}</span><UiBadge :tone="(data.failed_jobs_24h ?? 0) > 0 ? 'warning' : 'success'">{{ num(data.failed_jobs_24h) }}</UiBadge></li>
              </ul>
              <p class="mt-3 text-caption text-muted">{{ t('overview.dash.cached') }}</p>
            </template>
          </UiCard>
        </div>
      </template>

      <UiCard :title="t('overview.yourAccess')" :description="t(`states.overview.accessSub.${pluralForm(permissionCount, locale)}`, { role: session.staff.value?.role ? t(`roles.${session.staff.value.role}`) : '–', n: formatNumber(permissionCount, locale) })">
        <template #actions>
          <UiButton variant="secondary" size="sm" :aria-expanded="showPermissions" aria-controls="my-permissions" data-test="show-permissions" @click="showPermissions = !showPermissions">
            {{ showPermissions ? t('states.overview.hidePermissions') : t('states.overview.showPermissions') }}
          </UiButton>
        </template>
        <p class="text-sm text-muted">{{ t('states.overview.accessHint') }}</p>
        <div v-show="showPermissions" id="my-permissions" class="mt-4 grid gap-x-8 gap-y-4 sm:grid-cols-2 lg:grid-cols-3">
          <p v-if="!permissions.length" class="text-sm text-muted">{{ t('states.overview.noPermissions') }}</p>
          <section v-for="g in permissions" :key="g.area">
            <h3 class="text-caption font-semibold text-muted">{{ areaLabel(g.area) }}</h3>
            <ul class="mt-1.5 flex flex-col gap-1.5 text-sm">
              <li v-for="line in g.lines" :key="line.slug" class="flex items-start gap-2">
                <UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" />
                <span class="min-w-0">{{ permissionLabel(line) }} <span class="block"><bdi class="font-mono text-xs break-all text-muted" dir="ltr">{{ line.slug }}</bdi></span></span>
              </li>
            </ul>
          </section>
        </div>
      </UiCard>
    </div>
  </UiPage>
</template>
