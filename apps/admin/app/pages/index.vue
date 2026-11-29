<script setup lang="ts">
import type { components } from '~/types/api'

type Overview = components['schemas']['AdminOverview']

const { t, locale } = useI18n()
const session = useAdminSession()
useHead({ title: () => `${t('nav.overview')} · Trik admin` })

const canView = computed(() => session.can('platform.workspaces.view'))
const data = ref<Overview | null>(null)
const failed = ref(false)

onMounted(async () => {
  if (!canView.value) return
  try {
    data.value = (await adminCall(() => useAdminApi().GET('/admin/overview', { params: { query: { days: 14 } } }))).data
  } catch {
    failed.value = true
  }
})

const num = (n: number | undefined | null) => new Intl.NumberFormat(locale.value === 'ar' ? 'ar-EG' : 'en-GB').format(n ?? 0)
const ordersMax = computed(() => Math.max(1, ...(data.value?.orders ?? []).map((d) => d.count)))
const confirmedMax = computed(() => Math.max(1, ...(data.value?.confirmations ?? []).map((d) => d.confirmed + d.cancelled + d.escalated)))
const sent = computed(() => data.value?.messages_24h.sent ?? 0)
const failRate = computed(() => (sent.value ? (100 * (data.value?.messages_24h.failed ?? 0)) / sent.value : 0))
const total = (rows: { count: number }[] | undefined) => (rows ?? []).reduce((s, r) => s + r.count, 0)
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('overview.hello', { name: session.staff.value?.name ?? '' }) }}</h1>
    <p class="mt-2 text-muted">{{ canView ? t('overview.dash.sub') : t('overview.sub') }}</p>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>

    <template v-if="data">
      <dl class="mt-8 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('overview.dash.signups') }}</dt><dd class="mt-1 font-display text-2xl font-bold">{{ num(total(data.signups)) }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('overview.dash.active') }}</dt><dd class="mt-1 font-display text-2xl font-bold">{{ num(data.active_7d) }} <span class="text-sm font-normal text-muted">/ {{ num(data.workspaces) }}</span></dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('overview.dash.connected') }}</dt><dd class="mt-1 font-display text-2xl font-bold">{{ num(data.numbers_active) }} · {{ num(data.stores_active) }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('overview.dash.failures') }}</dt><dd class="mt-1 font-display text-2xl font-bold" :class="failRate > 5 ? 'text-danger' : ''" dir="ltr">{{ failRate.toFixed(1) }}%</dd></div>
      </dl>

      <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('overview.dash.orders') }}</h2>
          <div class="mt-4 flex h-32 items-end gap-1 border-b border-line" role="img" :aria-label="t('overview.dash.orders')">
            <div v-for="d in data.orders" :key="d.day" class="flex-1 rounded-t bg-indigo" :style="{ height: `${Math.max(3, (d.count / ordersMax) * 100)}%` }" :title="`${d.day}: ${d.count}`" />
          </div>
          <p class="mt-2 text-xs text-muted">{{ t('overview.dash.ordersHint', { n: num(total(data.orders)), days: data.days }) }}</p>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('overview.dash.confirmations') }}</h2>
          <div class="mt-4 flex h-32 items-end gap-1 border-b border-line" role="img" :aria-label="t('overview.dash.confirmations')">
            <div v-for="d in data.confirmations" :key="d.day" class="flex flex-1 flex-col justify-end" :style="{ height: `${Math.max(3, ((d.confirmed + d.cancelled + d.escalated) / confirmedMax) * 100)}%` }" :title="`${d.day}: ${d.confirmed} / ${d.cancelled} / ${d.escalated}`">
              <div class="rounded-t bg-success" :style="{ flex: d.confirmed }" /><div class="bg-warning" :style="{ flex: d.escalated }" /><div class="bg-mist" :style="{ flex: d.cancelled }" />
            </div>
          </div>
          <p class="mt-2 text-xs text-muted">{{ t('overview.dash.confirmationsHint') }}</p>
        </section>
      </div>

      <div class="mt-4 grid gap-4 lg:grid-cols-3">
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('overview.dash.messages') }}</h2>
          <dl class="mt-3 grid grid-cols-3 gap-2 text-center">
            <div><dt class="text-xs text-muted">{{ t('overview.dash.sent') }}</dt><dd class="font-display text-xl font-bold">{{ num(data.messages_24h.sent) }}</dd></div>
            <div><dt class="text-xs text-muted">{{ t('overview.dash.received') }}</dt><dd class="font-display text-xl font-bold">{{ num(data.messages_24h.received) }}</dd></div>
            <div><dt class="text-xs text-muted">{{ t('overview.dash.failed') }}</dt><dd class="font-display text-xl font-bold">{{ num(data.messages_24h.failed) }}</dd></div>
          </dl>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('overview.dash.codes') }}</h2>
          <ul v-if="data.failure_codes_24h?.length" class="mt-3 flex flex-col gap-1 text-sm">
            <li v-for="c in data.failure_codes_24h" :key="c.code" class="flex justify-between"><span class="font-mono" dir="ltr">{{ c.code }}</span><span>{{ num(c.count) }}</span></li>
          </ul>
          <p v-else class="mt-3 text-sm text-muted">{{ t('overview.dash.noFailures') }}</p>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('overview.dash.system') }}</h2>
          <ul class="mt-3 flex flex-col gap-1 text-sm">
            <li class="flex justify-between"><span>{{ t('overview.dash.backlog') }}</span><UiBadge :tone="(data.webhook_backlog ?? 0) > 100 ? 'warning' : 'success'">{{ num(data.webhook_backlog) }}</UiBadge></li>
            <li class="flex justify-between"><span>{{ t('overview.dash.failedJobs') }}</span><UiBadge :tone="(data.failed_jobs_24h ?? 0) > 0 ? 'warning' : 'success'">{{ num(data.failed_jobs_24h) }}</UiBadge></li>
          </ul>
          <p class="mt-3 text-xs text-muted">{{ t('overview.dash.cached') }}</p>
        </section>
      </div>
    </template>

    <section class="mt-8 rounded-2xl border border-line bg-white p-6" aria-labelledby="access">
      <h2 id="access" class="text-lg font-bold">{{ t('overview.yourAccess') }}</h2>
      <p class="mt-1 text-[15px] text-muted">{{ t('overview.role', { role: session.staff.value?.role ? t(`roles.${session.staff.value.role}`) : '' }) }}</p>
      <ul class="mt-4 flex flex-wrap gap-2">
        <li v-for="p in session.staff.value?.permissions ?? []" :key="p"><UiBadge>{{ p }}</UiBadge></li>
      </ul>
    </section>
  </div>
</template>
