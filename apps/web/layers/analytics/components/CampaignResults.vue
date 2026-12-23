<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from './ReportFacts.vue'
import type { ReportBar } from './ReportBars.vue'
import { formatLocalEstimate, formatUsd, shareOf } from '../utils/reports'

/**
 * One campaign's results (W25, #144): the orders its recipients placed in the days after, their value and what each cost,
 * how far the message got, and who opted out. In the end panel; on a phone under the campaign's row.
 */
type Result = components['schemas']['CampaignResult']
const props = withDefaults(defineProps<{ id: string; inline?: boolean }>(), { inline: false })
const emit = defineEmits<{ close: [] }>()

const { t, num, pct, money, locale } = useReportText()
const { can } = usePermissions()
const { enabled } = useFeatures()
const days = ref('7')
const report = useReport<Result>('campaign', () => useApi().GET('/analytics/campaigns/{campaign}/results', { params: { ...inWorkspace(), path: { campaign: props.id }, query: { days: Number(days.value) } } }), [() => props.id, days])
// the last campaign's numbers are not this one's
const data = computed(() => (report.data.value?.campaign_id === props.id ? report.data.value : null))
const body = { ...report, data }
const dayOptions = computed(() => ['1', '3', '7', '14', '30'].map((d) => ({ value: d, label: t(`reports.campaigns.window.${pluralForm(Number(d), locale.value)}`, { n: d }) })))
const brought = computed<ReportFact[]>(() => {
  const r = data.value
  if (!r) return []
  return [
    { id: 'orders', label: t('reports.campaigns.orders'), value: num(r.orders) },
    { id: 'revenue', label: t('reports.campaigns.revenue'), value: money(r.revenue_minor, r.currency) },
    { id: 'cost', label: t('reports.campaigns.cost'), value: formatUsd(r.cost_micros, locale.value), note: formatLocalEstimate(r.local_estimate, locale.value) },
    { id: 'per', label: t('reports.campaigns.perOrder'), value: r.cost_per_order_micros == null ? t('reports.campaigns.noOrders') : formatUsd(r.cost_per_order_micros, locale.value) },
  ]
})
const reach = computed<ReportBar[]>(() => {
  const r = data.value
  if (!r) return []
  return [
    { key: 'sent', label: t('reports.campaigns.sent'), value: r.sent, display: num(r.sent) },
    { key: 'delivered', label: t('reports.campaigns.delivered'), value: r.delivered, display: num(r.delivered), hint: pct(shareOf(r.delivered, r.sent)) },
    { key: 'read', label: t('reports.campaigns.read'), value: r.read, display: num(r.read), hint: pct(shareOf(r.read, r.delivered)) },
    { key: 'replied', label: t('reports.campaigns.replied'), value: r.replied, display: num(r.replied), hint: pct(shareOf(r.replied, r.delivered)) },
  ]
})
const rest = computed<ReportFact[]>(() => {
  const r = data.value
  if (!r) return []
  return [
    { id: 'out', label: t('reports.campaigns.optedOut'), value: num(r.opted_out), tone: r.opted_out ? 'warning' : 'default' },
    { id: 'failed', label: t('reports.campaigns.failed'), value: num(r.failed), tone: r.failed ? 'danger' : 'default' },
    { id: 'billable', label: t('reports.campaigns.billable'), value: num(r.billable) },
    { id: 'free', label: t('reports.campaigns.free'), value: num(r.free) },
  ]
})
const TONE = { draft: 'mute', scheduled: 'info', sending: 'info', completed: 'ok', cancelled: 'mute', failed: 'bad' } as const
const Panel = resolveComponent('UiEndPanel')
</script>

<template>
  <component :is="inline ? 'div' : Panel" v-bind="inline ? { class: 'space-y-3 pb-4' } : { title: data?.name ?? t('reports.campaigns.one') }" @close="emit('close')">
    <ReportBody :report="body" :missing="t('reports.campaigns.missing')">
      <template #loading><UiSkeletonRows shape="lines" /></template>
      <div v-if="data" class="space-y-3">
        <p v-if="!inline" class="flex flex-wrap items-center gap-x-2 gap-y-1 text-caption text-muted">
          <UiChip :tone="TONE[data.status]">{{ t(`campaigns.status.${data.status}`) }}</UiChip>
          <span v-if="data.started_at">{{ formatDateTime(data.started_at, locale) }}</span>
          <span v-if="data.template_category">· {{ t(`costs.category.${data.template_category}`, data.template_category) }}</span>
        </p>
        <UiSelect v-model="days" :label="t('reports.campaigns.windowLabel')" :options="dayOptions" :hint="t('reports.campaigns.windowHint')" />
        <div :class="inline ? '' : 'rounded-card border border-line bg-surface px-3 py-2.5'"><ReportFacts :items="brought" /></div>
        <section :class="inline ? '' : 'rounded-card border border-line bg-surface px-3 py-2.5'">
          <h3 class="mb-2.5 font-semibold">{{ t('reports.campaigns.reach') }}</h3>
          <p v-if="!data.sent" class="text-muted">{{ t('reports.campaigns.notSent') }}</p>
          <ReportBars v-else :items="reach" :max="data.sent" />
        </section>
        <div :class="inline ? '' : 'rounded-card border border-line bg-surface px-3 py-2.5'"><ReportFacts :items="rest" /></div>
        <p class="text-caption text-muted">{{ t('reports.campaigns.attribution') }} {{ t('reports.campaigns.ordersHelp') }}</p>
        <UiButton v-if="enabled('campaigns') && can('campaigns.campaigns.view')" block variant="secondary" :to="`/campaigns/${id}`">{{ t('reports.campaigns.open') }}<UiIcon name="chevronRight" :size="14" /></UiButton>
      </div>
    </ReportBody>
  </component>
</template>
