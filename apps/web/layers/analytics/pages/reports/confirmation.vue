<script setup lang="ts">
import type { components } from '~/types/api'

/** The confirmation report (#142): how many COD orders are confirmed, how fast, by whom, and why the rest were cancelled. */
type Report = components['schemas']['ConfirmationReport']

const { t, locale } = useI18n()
useHead({ title: () => `${t('confirmationReport.title')} · ${t('brand.name')}` })

const days = ref<7 | 30 | 90>(30)
const { data, status, refresh } = useAsyncData('confirmation-report', async (): Promise<Report> => {
  const to = new Date()
  const from = new Date(to.getTime() - (days.value - 1) * 86_400_000)
  const ymd = (d: Date) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Cairo' }).format(d)
  return (await call(useApi().GET('/analytics/confirmation', { params: { ...inWorkspace(), query: { from: ymd(from), to: ymd(to) } } }))).data
}, { watch: [days] })

const pct = (v?: number | null) => (v == null ? '–' : new Intl.NumberFormat(locale.value === 'ar' ? 'ar-EG' : 'en', { style: 'percent', maximumFractionDigits: 1 }).format(v))
const minutes = (m?: number | null) => {
  if (m == null) return '–'
  if (m < 60) return t('confirmationReport.minutes', { n: Math.round(m) })
  return t('confirmationReport.hours', { n: (m / 60).toFixed(1) })
}
const channelTotal = computed(() => Object.values(data.value?.by_channel ?? {}).reduce((a, b) => a + b, 0))
const reasonsTotal = computed(() => (data.value?.cancellation_reasons ?? []).reduce((a, r) => a + r.count, 0))
const maxDaily = computed(() => Math.max(1, ...(data.value?.daily ?? []).map((d) => d.placed)))
</script>

<template>
  <div class="mx-auto w-full max-w-5xl px-8 py-10">
    <NuxtLink to="/results" class="text-sm text-indigo-strong hover:underline">← {{ t('results.title') }}</NuxtLink>
    <header class="mt-2 flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 class="font-display text-4xl font-bold tracking-[-0.03em]">{{ t('confirmationReport.title') }}</h1>
        <p class="mt-2 text-muted">{{ t('confirmationReport.sub') }}</p>
      </div>
      <div class="flex gap-1" role="tablist">
        <UiButton v-for="d in ([7, 30, 90] as const)" :key="d" size="sm" role="tab" :aria-selected="days === d" :variant="days === d ? 'primary' : 'ghost'" @click="days = d">{{ t('confirmationReport.lastDays', { n: d }) }}</UiButton>
      </div>
    </header>

    <UiSkeleton v-if="status === 'pending' && !data" class="mt-8 h-64 w-full" />
    <p v-else-if="status === 'error'" class="mt-8 text-danger">{{ t('errors.generic') }} <button type="button" class="font-semibold underline" @click="refresh()">{{ t('inbox.tryAgain') }}</button></p>

    <template v-else-if="data">
      <UiEmptyState v-if="!data.totals.placed" class="mt-8" :title="t('confirmationReport.empty')" />
      <template v-else>
        <dl class="mt-8 grid grid-cols-2 gap-3 md:grid-cols-4">
          <div class="rounded-2xl border border-line bg-white p-5"><dt class="text-sm text-muted">{{ t('confirmationReport.rate') }}</dt><dd class="mt-1 font-display text-3xl font-bold">{{ pct(data.confirmation_rate) }}</dd>
            <dd class="text-xs text-muted">{{ t('confirmationReport.rateOf', { c: data.totals.confirmed, n: data.totals.confirmed + data.totals.cancelled }) }}</dd></div>
          <div class="rounded-2xl border border-line bg-white p-5"><dt class="text-sm text-muted">{{ t('confirmationReport.median') }}</dt><dd class="mt-1 font-display text-3xl font-bold">{{ minutes(data.time_to_confirm.median_minutes) }}</dd>
            <dd class="text-xs text-muted">{{ t('confirmationReport.p90', { v: minutes(data.time_to_confirm.p90_minutes) }) }}</dd></div>
          <div class="rounded-2xl border border-line bg-white p-5"><dt class="text-sm text-muted">{{ t('confirmationReport.withinHour') }}</dt><dd class="mt-1 font-display text-3xl font-bold">{{ pct(data.time_to_confirm.within_hour_share) }}</dd></div>
          <div class="rounded-2xl border border-line bg-white p-5"><dt class="text-sm text-muted">{{ t('confirmationReport.open') }}</dt><dd class="mt-1 font-display text-3xl font-bold">{{ data.totals.open }}</dd>
            <dd class="text-xs text-muted">{{ t('confirmationReport.placed', { n: data.totals.placed }) }}</dd></div>
        </dl>

        <div class="mt-4 grid gap-4 md:grid-cols-2">
          <section class="rounded-2xl border border-line bg-white p-5">
            <h2 class="font-display text-lg font-bold">{{ t('confirmationReport.byWhom') }}</h2>
            <ul class="mt-3 flex flex-col gap-2 text-sm">
              <li v-for="(n, ch) in data.by_channel" :key="ch">
                <div class="flex justify-between"><span>{{ t(`confirmationReport.channels.${ch}`, String(ch)) }}</span><span class="font-semibold">{{ n }} · {{ pct(channelTotal ? n / channelTotal : null) }}</span></div>
                <div class="mt-1 h-2 rounded-full bg-paper"><div class="h-2 rounded-full bg-indigo" :style="{ width: `${Math.round((channelTotal ? n / channelTotal : 0) * 100)}%` }" /></div>
              </li>
              <li v-if="!channelTotal" class="text-muted">{{ t('confirmationReport.none') }}</li>
            </ul>
          </section>
          <section class="rounded-2xl border border-line bg-white p-5">
            <h2 class="font-display text-lg font-bold">{{ t('confirmationReport.whyCancelled') }}</h2>
            <ul class="mt-3 flex flex-col gap-2 text-sm">
              <li v-for="r in data.cancellation_reasons" :key="r.code">
                <div class="flex justify-between"><span>{{ t(`cancelReasons.${r.code}`) }}</span><span class="font-semibold">{{ r.count }} · {{ pct(reasonsTotal ? r.count / reasonsTotal : null) }}</span></div>
                <div class="mt-1 h-2 rounded-full bg-paper"><div class="h-2 rounded-full bg-danger" :style="{ width: `${Math.round((reasonsTotal ? r.count / reasonsTotal : 0) * 100)}%` }" /></div>
              </li>
              <li v-if="!reasonsTotal" class="text-muted">{{ t('confirmationReport.none') }}</li>
            </ul>
          </section>
        </div>

        <section class="mt-4 rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('confirmationReport.daily') }}</h2>
          <div class="mt-4 flex h-40 items-end gap-1" role="img" :aria-label="t('confirmationReport.dailyLabel')">
            <div v-for="d in data.daily" :key="d.date" class="flex flex-1 flex-col justify-end" :title="t('confirmationReport.dayTip', { date: d.date, placed: d.placed, confirmed: d.confirmed, cancelled: d.cancelled })">
              <div class="rounded-t bg-danger/70" :style="{ height: `${(d.cancelled / maxDaily) * 100}%` }" />
              <div class="bg-success" :style="{ height: `${(d.confirmed / maxDaily) * 100}%` }" />
              <div class="bg-line" :style="{ height: `${((d.placed - d.confirmed - d.cancelled) / maxDaily) * 100}%` }" />
            </div>
          </div>
          <p class="mt-2 flex gap-4 text-xs text-muted"><span><span class="me-1 inline-block size-2 rounded-full bg-success" />{{ t('confirmationReport.legend.confirmed') }}</span><span><span class="me-1 inline-block size-2 rounded-full bg-danger/70" />{{ t('confirmationReport.legend.cancelled') }}</span><span><span class="me-1 inline-block size-2 rounded-full bg-line" />{{ t('confirmationReport.legend.open') }}</span></p>
        </section>
      </template>
    </template>
  </div>
</template>
