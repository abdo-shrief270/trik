<script setup lang="ts">
import type { components } from '~/types/api'
import { formatLocalEstimate, formatUsd } from '../../analytics/utils/reports'

/**
 * What this campaign will cost (#125), on the review step: the total, how it adds up per country, and what it does
 * to the month's budget. When the budget stops marketing and this send would pass it, it says so here, before the
 * button is pressed.
 */
type Estimate = components['schemas']['CampaignCostEstimate']
const props = withDefaults(defineProps<{ estimate: Estimate; /** The preview says the budget refuses this send. */ blocked?: boolean; /** The draft changed since: a new estimate is on its way. */ stale?: boolean }>(), { blocked: false, stale: false })
const { t, locale } = useI18n()
const { can } = usePermissions()

const num = (n: number) => formatNumber(n, locale.value)
const usd = (micros?: number | null) => formatUsd(micros, locale.value)
const budget = computed(() => props.estimate.budget)
const limit = computed(() => budget.value?.category_micros ?? budget.value?.monthly_micros ?? null)
const stopped = computed(() => props.blocked || (!!budget.value?.exceeds && !!budget.value?.hard_stop))
const markets = computed(() => props.estimate.by_market.filter((m) => m.recipients > 0))
const after = computed(() => (budget.value && limit.value ? Math.min(100, Math.round(((budget.value.spent_micros + props.estimate.cost_micros) / limit.value) * 100)) : null))
const now = computed(() => (budget.value && limit.value ? Math.min(100, Math.round((budget.value.spent_micros / limit.value) * 100)) : null))
</script>

<template>
  <CampaignSection id="cost" :n="4" :title="t('campaigns.cost.title')" :note="t('campaigns.compose.notes.cost')" :done="!stopped && !stale" data-campaign-cost :aria-busy="stale">
    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
      <p class="font-display text-kpi font-bold" :class="stale ? 'text-muted' : ''"><bdi>{{ usd(estimate.cost_micros) }}</bdi></p>
      <p class="text-body text-muted">{{ t('costs.estimate', { amount: formatLocalEstimate(estimate.local_estimate, locale) }) }}</p>
      <UiHelp :title="t('campaigns.cost.title')" :text="t('campaigns.cost.help')" :href="helpUrl('cost-estimate', locale)" />
    </div>
    <p class="mt-1 text-body text-muted">
      {{ t('campaigns.cost.for', { n: num(estimate.recipients), category: t(`costs.category.${estimate.category}`) }, estimate.recipients) }}
      <template v-if="estimate.free > 0">{{ t('campaigns.cost.free', { n: num(estimate.free) }) }}</template>
    </p>

    <!-- per country: the price differs by where the customer's number is -->
    <table v-if="markets.length" class="mt-4 w-full text-body">
      <caption class="sr-only">{{ t('campaigns.cost.byMarket') }}</caption>
      <thead>
        <tr class="border-b border-line text-caption text-muted">
          <th scope="col" class="py-1.5 text-start font-medium">{{ t('campaigns.cost.market') }}</th>
          <th scope="col" class="py-1.5 text-end font-medium">{{ t('campaigns.cost.recipients') }}</th>
          <th scope="col" class="py-1.5 text-end font-medium max-sm:hidden">{{ t('campaigns.cost.rate') }}</th>
          <th scope="col" class="py-1.5 text-end font-medium">{{ t('campaigns.cost.cost') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="m in markets" :key="m.market" class="border-b border-line last:border-0">
          <th scope="row" class="py-2 text-start font-normal">{{ t(`costs.market.${m.market}`) }}</th>
          <td class="py-2 text-end tabular-nums">{{ num(m.recipients) }}</td>
          <td class="py-2 text-end tabular-nums text-muted max-sm:hidden"><bdi>{{ usd(m.rate_micros) }}</bdi></td>
          <td class="py-2 text-end font-semibold tabular-nums"><bdi>{{ usd(m.cost_micros) }}</bdi></td>
        </tr>
      </tbody>
    </table>

    <!-- the budget: where the month stands, and where this send takes it -->
    <div v-if="budget && limit" class="mt-5 border-t border-line pt-4">
      <p class="text-body font-semibold">{{ t('campaigns.cost.budget') }}</p>
      <div class="relative mt-2 h-2 rounded-chip bg-surface-sunken" aria-hidden="true">
        <div class="absolute inset-y-0 start-0 rounded-chip" :class="budget.exceeds ? 'bg-danger/40' : 'bg-indigo/40'" :style="{ width: `${after}%` }" />
        <div class="absolute inset-y-0 start-0 rounded-chip bg-indigo" :style="{ width: `${now}%` }" />
      </div>
      <p class="mt-2 text-body text-muted">
        {{ t('campaigns.cost.spent', { spent: usd(budget.spent_micros), limit: usd(limit) }) }}
        <span :class="{ 'font-semibold text-danger': budget.exceeds }">{{ budget.exceeds ? t('campaigns.cost.over', { by: usd(Math.abs(budget.remaining_after_micros ?? 0)) }) : t('campaigns.cost.leftAfter', { left: usd(budget.remaining_after_micros) }) }}</span>
      </p>
    </div>
    <p v-else class="mt-4 text-caption text-muted">
      {{ t('campaigns.cost.noBudget') }}
      <NuxtLink v-if="can('message_costs.budget.manage')" to="/settings/message-costs" class="font-semibold text-indigo hover:underline">{{ t('costs.meter.setBudget') }}</NuxtLink>
    </p>

    <UiAlert v-if="stopped" tone="danger" class="mt-4" :title="t('campaigns.cost.blockedTitle')" data-budget-blocked>
      {{ t('campaigns.cost.blockedBody') }}
      <template v-if="can('message_costs.budget.manage')" #action><UiButton to="/settings/message-costs" variant="secondary" size="sm">{{ t('campaigns.cost.changeBudget') }}</UiButton></template>
    </UiAlert>
    <UiAlert v-else-if="budget?.exceeds" tone="warning" class="mt-4" :title="t('campaigns.cost.overTitle')">{{ t('campaigns.cost.overBody') }}</UiAlert>
    <p class="mt-4 text-caption text-muted">{{ t('campaigns.cost.note') }}</p>
  </CampaignSection>
</template>
