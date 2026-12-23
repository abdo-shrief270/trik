<script setup lang="ts">
import type { ReportFact } from './ReportFacts.vue'
import { alertsSent, formatUsd, meterTone, numberLabel } from '../utils/reports'

/**
 * This month's WhatsApp budget (W23, W35, #133, #134, #136): how much is spent, which alerts went out, what happens at 100% and
 * the free replies left on each number. Follows deliveries live (useCostMeter). `short`: the overview's version.
 */
const props = withDefaults(defineProps<{ short?: boolean }>(), { short: false })
const { t, locale, num } = useReportText()
const { can } = usePermissions()
const { meter, allowed } = useCostMeter()
const { byId } = useWhatsAppNumbers()
const budget = computed(() => meter.value?.budget ?? null)
const percent = computed(() => (budget.value?.monthly_micros != null ? budget.value.percent ?? 0 : null))
const tone = computed(() => meterTone(percent.value))
const usd = (m?: number | null) => formatUsd(m, locale.value)
const month = computed(() => (meter.value ? monthLabel(`${meter.value.month.month}-01`, locale.value).replace(/\s*\d{4}$/, '') : ''))
const facts = computed<ReportFact[]>(() => {
  if (!meter.value) return []
  const sent = alertsSent(budget.value)
  return [
    { id: 'today', label: t('costs.meter.today'), value: usd(meter.value.today.cost_micros) },
    ...(percent.value !== null ? [
      { id: 'alerts', label: t('reports.budget.alerts'), value: sent.length ? sent.map((s) => `${num(s)}%`).join(' · ') : t('reports.budget.noAlerts') },
      { id: 'stop', label: t('reports.budget.at100'), value: t(budget.value?.hard_stop_marketing ? 'reports.budget.stops' : 'reports.budget.goesOn') },
    ] : []),
    ...meter.value.free_tier.map((f) => ({ id: f.number_id, label: t('costs.meter.freeOn', { number: numberLabel(byId(f.number_id)) ?? t('costs.meter.number') }), value: t('costs.meter.freeValue', { left: num(f.remaining), all: num(f.allowance) }) })),
  ]
})
const link = computed(() => (can('message_costs.budget.manage') ? t(percent.value === null ? 'costs.meter.setBudget' : 'reports.budget.change') : ''))
</script>

<template>
  <UiCard v-if="allowed && meter" :title="t(props.short ? 'reports.budget.title' : 'reports.budget.titleMonth', { month })">
    <template #actions>
      <UiChip v-if="props.short && percent !== null" :tone="{ default: 'ok', warning: 'warn', danger: 'bad' }[tone] as 'ok'">{{ t(`reports.budget.state.${tone}`) }}</UiChip>
      <NuxtLink v-else-if="!props.short && link" to="/settings/message-costs" class="relative text-caption text-indigo hit-44 hover:underline">{{ link }}</NuxtLink>
    </template>
    <p class="flex flex-wrap items-baseline justify-between gap-x-3">
      <span><bdi class="font-bold tabular-nums" :class="props.short ? 'text-h2' : ''">{{ usd(meter.month.cost_micros) }}</bdi><span v-if="percent !== null" class="text-muted">{{ ' ' }}{{ t('reports.budget.of', { budget: usd(budget?.monthly_micros) }) }}</span></span>
      <span v-if="percent !== null" class="font-semibold tabular-nums" :class="{ 'text-warning': tone === 'warning', 'text-danger': tone === 'danger' }">{{ num(percent) }}%</span>
    </p>
    <UiProgress v-if="percent !== null" class="mt-2" :value="Math.min(100, percent)" :label="t('reports.budget.title')" :value-text="`${num(percent)}%`" :tone="tone === 'default' ? 'indigo' : tone" />
    <p v-else class="mt-1 text-muted">{{ t('costs.meter.noBudget') }}</p>
    <ReportFacts v-if="!props.short" class="mt-3" :items="facts" />
    <p v-if="percent !== null" class="mt-3 text-caption text-muted">{{ budget?.hard_stop_marketing ? t(tone === 'danger' ? 'costs.meter.stopOn' : 'costs.meter.stopArmed') : '' }} {{ t('reports.budget.neverStop') }}</p>
    <NuxtLink v-if="props.short && link" to="/settings/message-costs" class="relative mt-2 inline-block text-indigo hit-44 hover:underline">{{ link }}</NuxtLink>
  </UiCard>
</template>
