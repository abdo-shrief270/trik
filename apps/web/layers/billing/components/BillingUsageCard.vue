<script setup lang="ts">
import { money, usageBars, usageMeter, type Usage } from '../utils/billing'

/**
 * Processed orders this period (#152): used, included and left, the forecast at the pace so far and what the orders
 * past the bundle would cost, and a small chart by day. The chart reads left to right in both languages (time on an
 * axis), with the same numbers as a table for screen readers.
 */
const props = defineProps<{ usage: Usage | null; loading: boolean; failed: boolean }>()
defineEmits<{ retry: [] }>()
const { t, locale } = useI18n()

const n = (v: number) => formatNumber(v, locale.value)
const meter = computed(() => (props.usage ? usageMeter(props.usage) : { percent: 0, over: false }))
const chart = computed(() => usageBars(props.usage?.by_day ?? []))
const day = (d: string, style: 'short' | 'medium' = 'short') => formatDate(`${d}T12:00:00Z`, locale.value, style, 'UTC')
const edges = computed(() => {
  const b = chart.value.bars
  return b.length ? [b[0]!.date, b[b.length - 1]!.date] : []
})
const table = ref(false)
</script>

<template>
  <SettingsCard id="usage" :title="t('billing.usage.title')" :description="t('settingsUi.billing.usageSub')" padded>
    <template #actions><UiHelp :title="t('help.billingUsage.title')" :text="t('help.billingUsage.body')" :href="helpUrl('billing-usage', locale)" /></template>

    <div v-if="loading && !usage" aria-busy="true"><UiSkeleton class="h-6 w-56" /><UiSkeleton class="mt-4 h-3 w-full" /><UiSkeleton class="mt-6 h-32 w-full" /></div>
    <UiErrorState v-else-if="failed || !usage" compact :message="t('billing.usage.failed')" @retry="$emit('retry')" />
    <template v-else>
      <p class="flex flex-wrap items-baseline gap-x-2">
        <span class="font-display text-h2 font-bold tabular-nums"><bdi>{{ n(usage.used) }}</bdi></span>
        <span class="text-body text-muted">{{ t('billing.usage.of', { n: n(usage.included) }) }} · {{ t('billing.usage.period', { from: formatDate(usage.period.start, locale, 'medium'), to: formatDate(usage.period.end, locale, 'medium') }) }}</span>
      </p>
      <div
        class="mt-3 h-2.5 overflow-hidden rounded-chip bg-surface-sunken" role="progressbar" :aria-label="t('billing.usage.title')"
        :aria-valuenow="meter.percent" aria-valuemin="0" aria-valuemax="100" :aria-valuetext="t('billing.usage.of', { n: n(usage.included) }) + ' · ' + n(usage.used)"
      >
        <div class="h-full rounded-chip" :class="meter.over ? 'bg-warning' : 'bg-indigo'" :style="{ width: `${meter.percent}%` }" />
      </div>

      <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-body md:grid-cols-4">
        <div><dt class="text-caption text-muted">{{ t('billing.usage.remaining') }}</dt><dd class="font-semibold tabular-nums"><bdi>{{ n(usage.remaining) }}</bdi></dd></div>
        <div><dt class="text-caption text-muted">{{ t('billing.usage.forecast') }}</dt><dd class="font-semibold tabular-nums"><bdi>{{ n(usage.forecast) }}</bdi></dd></div>
        <div v-if="!usage.trial"><dt class="text-caption text-muted">{{ t('billing.usage.overage') }}</dt><dd class="font-semibold tabular-nums"><bdi>{{ money(usage.overage_amount, locale, usage.currency) }}</bdi></dd></div>
        <div v-if="!usage.trial"><dt class="text-caption text-muted">{{ t('billing.usage.forecastOverage') }}</dt><dd class="font-semibold tabular-nums"><bdi>{{ money(usage.forecast_overage_amount, locale, usage.currency) }}</bdi></dd></div>
      </dl>
      <p class="mt-3 text-caption text-muted">
        <template v-if="usage.trial">{{ t('billing.usage.trialNote', { n: n(usage.included) }) }}</template>
        <template v-else-if="usage.overage_orders > 0">{{ t('billing.usage.overNote', { n: n(usage.overage_orders), price: money(usage.overage_price, locale, usage.currency) }, usage.overage_orders) }}</template>
        <template v-else>{{ t('billing.usage.priceNote', { price: money(usage.overage_price, locale, usage.currency) }) }}</template>
      </p>

      <div v-if="chart.bars.length" class="mt-5">
        <div class="flex items-center justify-between gap-3">
          <h3 class="text-caption font-semibold">{{ t('billing.usage.byDay') }}</h3>
          <button type="button" class="relative text-caption text-indigo hit-44 hover:underline" :aria-expanded="table" @click="table = !table">{{ t(table ? 'billing.usage.showChart' : 'billing.usage.showTable') }}</button>
        </div>
        <!-- Time runs left to right in both languages: the plot and its axis stay LTR. -->
        <div v-if="!table" class="mt-2" dir="ltr" aria-hidden="true">
          <div class="flex items-stretch gap-2">
            <div class="flex w-8 shrink-0 flex-col justify-between text-end text-micro text-muted tabular-nums"><span>{{ n(chart.top) }}</span><span>0</span></div>
            <div class="flex h-28 min-w-0 flex-1 items-end gap-px border-b border-s border-line">
              <div v-for="b in chart.bars" :key="b.date" class="flex h-full min-w-0 flex-1 items-end" :title="`${day(b.date, 'medium')}: ${n(b.orders)}`">
                <div class="ui-draw-bar w-full rounded-t-sm bg-indigo" :style="{ height: `${b.height}%` }" />
              </div>
            </div>
          </div>
          <div class="ms-10 mt-1 flex justify-between text-micro text-muted"><span v-for="d in edges" :key="d">{{ day(d) }}</span></div>
        </div>
        <div v-else class="mt-2 max-h-64 overflow-y-auto rounded-control border border-line">
          <table class="w-full text-caption">
            <caption class="sr-only">{{ t('billing.usage.byDay') }}</caption>
            <thead class="text-caption text-muted"><tr><th scope="col" class="px-3 py-2 text-start font-medium">{{ t('billing.usage.day') }}</th><th scope="col" class="px-3 py-2 text-end font-medium">{{ t('billing.usage.orders') }}</th></tr></thead>
            <tbody class="divide-y divide-line"><tr v-for="b in chart.bars" :key="b.date"><td class="px-3 py-1.5">{{ day(b.date, 'medium') }}</td><td class="px-3 py-1.5 text-end tabular-nums"><bdi>{{ n(b.orders) }}</bdi></td></tr></tbody>
          </table>
        </div>
        <p class="sr-only">{{ t('billing.usage.chartSummary', { n: n(usage.used), days: n(chart.bars.length) }, usage.used) }}</p>
      </div>
    </template>
  </SettingsCard>
</template>
