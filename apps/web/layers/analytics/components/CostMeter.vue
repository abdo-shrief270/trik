<script setup lang="ts">
import { formatLocalEstimate, formatUsd, meterTone, numberLabel } from '../utils/reports'

/**
 * What WhatsApp has cost this month, at a glance (#133, #134, #136): the amount, how much of the budget it is, today,
 * and the free service messages left on each number. Follows deliveries live. Shows nothing where reports are off
 * or for someone who may not see costs. `compact`: one quiet card for Home.
 */
withDefaults(defineProps<{ compact?: boolean }>(), { compact: false })
const { t, locale } = useI18n()
const { can } = usePermissions()
const { meter, status, allowed } = useCostMeter()
const { byId } = useWhatsAppNumbers()

const budget = computed(() => meter.value?.budget ?? null)
const hasBudget = computed(() => budget.value?.monthly_micros != null)
const percent = computed(() => (hasBudget.value ? budget.value?.percent ?? 0 : null))
const tone = computed(() => meterTone(percent.value))
const BAR = { default: 'bg-indigo', warning: 'bg-warning', danger: 'bg-danger' } as const
const num = (n: number) => formatNumber(n, locale.value)
const tiers = computed(() => (meter.value?.free_tier ?? []).map((f) => ({ ...f, name: numberLabel(byId(f.number_id)) ?? t('costs.meter.number') })))
const canBudget = computed(() => can('message_costs.budget.manage'))
</script>

<template>
  <UiCard v-if="allowed && (meter || status === 'pending')" :title="t('costs.meter.title')" :aria-busy="!meter">
    <template #help><UiHelp :title="t('costs.meter.title')" :text="t('costs.meter.help')" :href="helpUrl('costs-and-budget', locale)" /></template>
    <template #actions><UiButton variant="ghost" size="sm" to="/reports/costs">{{ t('costs.meter.details') }}<UiIcon name="chevronRight" :size="16" /></UiButton></template>

    <div v-if="!meter" class="space-y-3"><UiSkeleton class="h-9 w-40" /><UiSkeleton class="h-2 w-full" /><UiSkeleton class="h-4 w-56" /></div>
    <div v-else :class="compact ? 'grid gap-x-10 gap-y-4 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]' : 'space-y-5'">
      <div>
        <p class="font-display text-h1 font-bold tracking-[-0.02em] tabular-nums"><bdi>{{ formatUsd(meter.month.cost_micros, locale) }}</bdi></p>
        <p class="mt-0.5 text-caption text-muted">{{ t('costs.estimate', { amount: formatLocalEstimate(meter.local_estimate.month, locale) }) }}</p>

        <!-- the budget: a bar in words first ("62% of USD 50"), amber from 80%, red at 100% -->
        <div v-if="hasBudget" class="mt-4">
          <div class="flex items-baseline justify-between gap-3 text-sm">
            <span :class="{ 'font-semibold text-warning': tone === 'warning', 'font-semibold text-danger': tone === 'danger' }">{{ t(`costs.meter.budget.${tone}`, { p: num(percent ?? 0), budget: formatUsd(budget?.monthly_micros, locale) }) }}</span>
          </div>
          <div class="mt-1.5 h-2 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-2 rounded-chip" :class="BAR[tone]" :style="{ width: `${Math.min(100, Math.max(percent ? 2 : 0, percent ?? 0))}%` }" /></div>
          <p v-if="budget?.hard_stop_marketing" class="mt-1.5 text-caption text-muted">{{ t(tone === 'danger' ? 'costs.meter.stopOn' : 'costs.meter.stopArmed') }}</p>
        </div>
        <p v-else class="mt-4 text-sm text-muted">
          {{ t('costs.meter.noBudget') }}
          <NuxtLink v-if="canBudget" to="/settings/message-costs" class="font-semibold text-indigo hover:underline">{{ t('costs.meter.setBudget') }}</NuxtLink>
        </p>
      </div>

      <dl class="space-y-3 text-sm">
        <div class="flex items-baseline justify-between gap-3">
          <dt class="text-muted">{{ t('costs.meter.today') }}</dt>
          <dd class="font-semibold tabular-nums"><bdi>{{ formatUsd(meter.today.cost_micros, locale) }}</bdi></dd>
        </div>
        <div class="flex items-baseline justify-between gap-3">
          <dt class="text-muted">{{ t('costs.meter.messages') }}</dt>
          <dd class="tabular-nums">{{ t('costs.meter.messagesValue', { n: num(meter.month.messages), free: num(meter.month.free) }) }}</dd>
        </div>
        <!-- the free allowance: Meta gives each number free service messages every month -->
        <div v-for="f in (compact ? tiers.slice(0, 1) : tiers)" :key="f.number_id">
          <div class="flex items-baseline justify-between gap-3">
            <dt class="min-w-0 truncate text-muted">{{ tiers.length > 1 && !compact ? t('costs.meter.freeOn', { number: f.name }) : t('costs.meter.free') }}</dt>
            <dd class="shrink-0 tabular-nums">{{ t('costs.meter.freeValue', { left: num(f.remaining), all: num(f.allowance) }) }}</dd>
          </div>
          <div class="mt-1.5 h-1.5 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-1.5 rounded-chip bg-line-strong" :style="{ width: `${f.allowance > 0 ? Math.min(100, Math.round((f.used / f.allowance) * 100)) : 0}%` }" /></div>
        </div>
      </dl>
    </div>
  </UiCard>
</template>
