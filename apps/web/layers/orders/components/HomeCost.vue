<script setup lang="ts">
import { formatUsd, meterTone } from '../../analytics/utils/reports'

/**
 * Home: what WhatsApp has cost this month against the budget (#133, #134), today's part, and what stops at 100%. The
 * messages and the free allowance per number are one tap away, in the cost report. Nothing where reports are off or
 * for someone who may not see costs.
 */
const { t, locale } = useI18n()
const { can } = usePermissions()
const { meter, allowed } = useCostMeter()
const budget = computed(() => meter.value?.budget ?? null)
const percent = computed(() => (budget.value?.monthly_micros != null ? budget.value.percent ?? 0 : null))
const tone = computed(() => meterTone(percent.value))
const bar = { default: 'indigo', warning: 'warning', danger: 'danger' } as const
const spent = computed(() => formatUsd(meter.value?.month.cost_micros, locale.value))
const line = computed(() => (percent.value === null ? t('home.cost.month', { used: spent.value }) : t('home.cost.of', { used: spent.value, budget: formatUsd(budget.value?.monthly_micros, locale.value) })))
</script>

<template>
  <HomeCard v-if="allowed && meter" :title="t('home.cost.title')">
    <template #end><NuxtLink to="/reports/costs" class="relative text-caption font-medium text-indigo hit-44 hover:underline">{{ t('costs.meter.details') }}</NuxtLink></template>
    <p class="mt-2 flex items-baseline justify-between gap-3">
      <bdi class="text-muted">{{ line }}</bdi>
      <span v-if="percent !== null" class="font-semibold" :class="{ 'text-warning': tone === 'warning', 'text-danger': tone === 'danger' }">{{ formatPercent(percent / 100, locale, 0) }}</span>
    </p>
    <UiProgress v-if="percent !== null" class="mt-1.5" :value="percent" :tone="bar[tone]" :label="t('home.cost.title')" :value-text="line" />
    <p v-if="percent !== null && budget?.hard_stop_marketing" class="mt-2 text-caption" :class="percent >= 100 ? 'text-danger' : 'text-muted'">{{ t(percent >= 100 ? 'home.cost.stopped' : 'home.cost.stop') }}</p>
    <p class="mt-1.5 text-caption text-muted"><bdi>{{ t('home.cost.today', { used: formatUsd(meter.today.cost_micros, locale) }) }}</bdi></p>
    <p v-if="percent === null" class="mt-1.5 text-caption text-muted">
      {{ t('costs.meter.noBudget') }}
      <NuxtLink v-if="can('message_costs.budget.manage')" to="/settings/message-costs" class="font-medium text-indigo hover:underline">{{ t('costs.meter.setBudget') }}</NuxtLink>
    </p>
  </HomeCard>
</template>
