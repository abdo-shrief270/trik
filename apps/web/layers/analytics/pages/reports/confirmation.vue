<script setup lang="ts">
import type { components } from '~/types/api'

/** The confirmation report (#142): how many COD orders are confirmed, how fast, by whom, and why the rest were cancelled. */
type Report = components['schemas']['ConfirmationReport']

const { t, locale } = useI18n()
useHead({ title: () => `${t('confirmationReport.title')} · ${t('brand.name')}` })

const period = ref('30')
const days = computed(() => Number(period.value))
const { data, status, error, refresh } = useAsyncData('confirmation-report', async (): Promise<Report> => {
  const to = new Date()
  const from = new Date(to.getTime() - (days.value - 1) * 86_400_000)
  const ymd = (d: Date) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Cairo' }).format(d)
  return (await call(useApi().GET('/analytics/confirmation', { params: { ...inWorkspace(), query: { from: ymd(from), to: ymd(to) } } }))).data
}, { watch: [days] })

const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const { enabled, loaded: featuresLoaded } = useFeatures()
const reportsOn = computed(() => featuresLoaded.value && enabled('reports'))
const num = (n?: number | null) => formatNumber(n, locale.value)
const pct = (v?: number | null) => (v == null ? '–' : formatPercent(v, locale.value))
const minutes = (m?: number | null) => {
  if (m == null) return '–'
  if (m < 59.5) return t(`confirmationReport.minutes.${pluralForm(Math.round(m), locale.value)}`, { n: Math.round(m) })
  const hours = Math.round(m / 6) / 10
  return t(`confirmationReport.hours.${pluralForm(hours, locale.value)}`, { n: formatNumber(hours, locale.value, { maximumFractionDigits: 1 }) })
}
const channelTotal = computed(() => Object.values(data.value?.by_channel ?? {}).reduce((a, b) => a + b, 0))
const reasonsTotal = computed(() => (data.value?.cancellation_reasons ?? []).reduce((a, r) => a + r.count, 0))
const maxDaily = computed(() => Math.max(1, ...(data.value?.daily ?? []).map((d) => d.placed)))
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('confirmationReport.title')" :subtitle="t('confirmationReport.sub')" :back-to="reportsOn ? '/reports' : '/results'" :back-label="reportsOn ? t('reports.title') : t('results.title')" :help-href="helpUrl('results', locale)">
      <template #actions>
        <UiSegmented v-model="period" :label="t('confirmationReport.period')" :options="['7', '30', '90'].map((d) => ({ value: d, label: t(`confirmationReport.lastDays.${pluralForm(Number(d), locale)}`, { n: d }) }))" />
      </template>
    </UiPageHeader>

    <!-- Loading: the four tiles, the two breakdowns, the chart -->
    <div v-if="status === 'pending' && !data" aria-busy="true">
      <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <UiStat :label="t('confirmationReport.rate')" loading /><UiStat :label="t('confirmationReport.median')" loading /><UiStat :label="t('confirmationReport.withinHour')" loading /><UiStat :label="t('confirmationReport.open')" loading />
      </div>
      <div class="mt-4 grid gap-4 md:grid-cols-2"><UiSkeleton class="h-44 w-full !rounded-card" /><UiSkeleton class="h-44 w-full !rounded-card" /></div>
      <UiSkeleton class="mt-4 h-60 w-full !rounded-card" />
    </div>
    <UiErrorState
      v-else-if="status === 'error'"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <template v-else-if="data">
      <UiCard v-if="!data.totals.placed">
        <UiEmptyState variant="filtered" icon="results" :title="t('confirmationReport.empty')" :body="t('confirmationReport.emptyBody')">
          <UiButton v-if="period !== '90'" variant="secondary" size="sm" @click="period = '90'">{{ t(`confirmationReport.lastDays.${pluralForm(90, locale)}`, { n: 90 }) }}</UiButton>
        </UiEmptyState>
      </UiCard>
      <template v-else>
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4" :class="{ 'opacity-60': status === 'pending' }">
          <UiStat :label="t('confirmationReport.rate')" :value="pct(data.confirmation_rate)" :hint="t('confirmationReport.rateOf', { c: num(data.totals.confirmed), n: num(data.totals.confirmed + data.totals.cancelled) })" />
          <UiStat :label="t('confirmationReport.median')" :value="minutes(data.time_to_confirm.median_minutes)" :hint="t('confirmationReport.p90', { v: minutes(data.time_to_confirm.p90_minutes) })">
            <template #help><UiHelp :title="t('confirmationReport.median')" :text="t('confirmationReport.medianHint')" :href="helpUrl('results', locale)" /></template>
          </UiStat>
          <UiStat :label="t('confirmationReport.withinHour')" :value="pct(data.time_to_confirm.within_hour_share)" />
          <UiStat :label="t('confirmationReport.open')" :value="data.totals.open" :hint="t('confirmationReport.placed', { n: num(data.totals.placed) })" />
        </div>

        <div class="mt-4 grid gap-4 md:grid-cols-2">
          <UiCard :title="t('confirmationReport.byWhom')">
            <ul class="flex flex-col gap-3 text-sm">
              <li v-for="(n, ch) in data.by_channel" :key="ch">
                <div class="flex justify-between gap-3"><span>{{ t(`confirmationReport.channels.${ch}`, String(ch)) }}</span><span class="font-semibold tabular-nums"><bdi>{{ num(n) }} · {{ pct(channelTotal ? n / channelTotal : null) }}</bdi></span></div>
                <div class="mt-1 h-2 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-2 rounded-chip bg-indigo" :style="{ width: `${Math.round((channelTotal ? n / channelTotal : 0) * 100)}%` }" /></div>
              </li>
              <li v-if="!channelTotal" class="text-muted">{{ t('confirmationReport.none') }}</li>
            </ul>
          </UiCard>
          <UiCard :title="t('confirmationReport.whyCancelled')">
            <ul class="flex flex-col gap-3 text-sm">
              <li v-for="r in data.cancellation_reasons" :key="r.code">
                <div class="flex justify-between gap-3"><span>{{ t(`cancelReasons.${r.code}`) }}</span><span class="font-semibold tabular-nums"><bdi>{{ num(r.count) }} · {{ pct(reasonsTotal ? r.count / reasonsTotal : null) }}</bdi></span></div>
                <div class="mt-1 h-2 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-2 rounded-chip bg-danger" :style="{ width: `${Math.round((reasonsTotal ? r.count / reasonsTotal : 0) * 100)}%` }" /></div>
              </li>
              <li v-if="!reasonsTotal" class="text-muted">{{ t('confirmationReport.none') }}</li>
            </ul>
          </UiCard>
        </div>

        <UiCard class="mt-4" :title="t('confirmationReport.daily')">
          <div>
            <div class="flex h-40 items-end gap-px sm:gap-1" role="img" :aria-label="t('confirmationReport.dailyLabel')">
              <div v-for="d in data.daily" :key="d.date" class="flex h-full min-w-0 flex-1 flex-col justify-end" :title="t('confirmationReport.dayTip', { date: formatDate(`${d.date}T12:00:00`, locale, 'short'), placed: num(d.placed), confirmed: num(d.confirmed), cancelled: num(d.cancelled) })">
                <div class="rounded-t-sm bg-danger/70" :style="{ height: `${(d.cancelled / maxDaily) * 100}%` }" />
                <div class="bg-success" :style="{ height: `${(d.confirmed / maxDaily) * 100}%` }" />
                <div class="bg-line-strong/50" :style="{ height: `${((d.placed - d.confirmed - d.cancelled) / maxDaily) * 100}%` }" />
              </div>
            </div>
            <p class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-caption text-muted">
              <span><span class="me-1 inline-block size-2 rounded-chip bg-success" />{{ t('confirmationReport.legend.confirmed') }}</span>
              <span><span class="me-1 inline-block size-2 rounded-chip bg-danger/70" />{{ t('confirmationReport.legend.cancelled') }}</span>
              <span><span class="me-1 inline-block size-2 rounded-chip bg-line-strong/50" />{{ t('confirmationReport.legend.open') }}</span>
            </p>
          </div>
        </UiCard>
      </template>
    </template>
  </UiPage>
</template>
