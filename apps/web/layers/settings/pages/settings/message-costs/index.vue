<script setup lang="ts">
import type { TableColumn } from '../../../../ui/components/UiTable.vue'
import { formatLocalEstimate, formatUsd, meterTone, microsToLocalMinor, numberLabel, spentPercent } from '../../../../analytics/utils/reports'
import { BUDGET_CATEGORIES, budgetFormFrom, budgetPayload, budgetProblems, usdToMicros, type BudgetCategory } from '../../../utils/messageBudget'

/**
 * S21, WhatsApp message costs and the budget (#133, #134, #136): what was spent this month, a monthly budget with
 * optional caps per kind of message, the alerts at 50, 80 and 100%, and the switch that stops marketing campaigns when
 * it is spent. Everyone who sees reports can read it; `message_costs.budget.manage` changes it.
 */
const { t, te, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()
const { meter, refresh: refreshMeter } = useCostMeter()
const { byId } = useWhatsAppNumbers()
useHead({ title: () => `${t('settingsNav.messageCosts')} · ${t('brand.name')}` })
const canManage = computed(() => can('message_costs.budget.manage'))
// profit is on but reports are not: the page of this section is the product costs
watchEffect(() => { if (!enabled('reports') && enabled('profit') && can('profit.finance.read')) void navigateTo('/settings/message-costs/products', { replace: true }) })

const { data: budget, status, error, refresh } = useAsyncData(() => `message-budget:${session.workspaceId}`, async () => (await call(useApi().GET('/message-costs/budget', { params: inWorkspace() }))).data, { watch: [() => session.workspaceId] })
const loadError = computed(() => { const e: unknown = error.value?.cause ?? error.value; return e instanceof ApiError ? e : null })
const form = useSettingsDraft(() => (budget.value ? { ...budgetFormFrom(budget.value) } : null))
const f = form.draft
const attempted = ref(false)
const problems = computed(() => (f.value ? budgetProblems(f.value) : {}))
const errorOf = (k: 'monthly' | BudgetCategory | 'hardStop') => (problems.value[k] && (attempted.value || problems.value[k] !== 'hard-stop-needs-limit') ? t(`budget.problem.${problems.value[k]}`) : undefined)
const rate = computed(() => meter.value?.local_estimate.month.rate_per_usd ?? null)
const egp = (text: string) => {
  const micros = usdToMicros(text)
  return typeof micros === 'number' && micros > 0 && rate.value ? t('costs.estimate', { amount: formatLocalEstimate({ amount_minor: microsToLocalMinor(micros, rate.value), currency: 'EGP' }, locale.value) }) : ''
}
const num = (n: number) => formatNumber(n, locale.value)
const usd = (micros: number) => formatUsd(micros, locale.value)
const percent = computed(() => spentPercent(budget.value?.spent_micros ?? 0, budget.value?.monthly_micros))
const tone = computed(() => meterTone(percent.value))
const BAR = { default: 'bg-indigo', warning: 'bg-warning', danger: 'bg-danger' } as const
const monthName = computed(() => (budget.value?.month ? new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', timeZone: 'UTC' }).format(new Date(`${budget.value.month}-01T12:00:00Z`)) : ''))
const sent = (scope: string) => (budget.value?.alerts ?? []).filter((a) => a.scope === scope).map((a) => a.level)
const { busy, run } = useSettingsAction()
async function save() {
  attempted.value = true
  if (!f.value || Object.keys(problems.value).length) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    budget.value = (await call(useApi().PUT('/message-costs/budget', { params: inWorkspace(), body: budgetPayload(f.value!) }))).data
    form.commit({ ...budgetFormFrom(budget.value) })
    attempted.value = false
    void refreshMeter()
  }, t('budget.saved'))
}
const columns = computed<TableColumn[]>(() => [{ id: 'kind', label: t('costsPage.kind'), primary: true }, { id: 'spent', label: t('costsPage.spentMonth'), numeric: true }, { id: 'limit', label: t('costsPage.limit'), align: 'end', class: 'md:w-44' }])
const rows = BUDGET_CATEGORIES.map((id) => ({ id }))

// ---- what Meta charges where the seller's customers are (Egypt first)
const { data: rates } = useAsyncData(() => `message-rates:${session.workspaceId}`, async () => { try { return (await call(useApi().GET('/message-costs/rates', { params: inWorkspace() }))).data } catch { return [] } }, { default: () => [], watch: [() => session.workspaceId] })
const market = ref('egypt')
const markets = computed(() => [...new Set(rates.value.map((r) => r.market))].map((m) => ({ value: m, label: te(`costs.market.${m}`) ? t(`costs.market.${m}`) : m })))
const marketRates = computed(() => BUDGET_CATEGORIES.flatMap((c) => { const r = rates.value.find((x) => x.market === market.value && x.category === c); return r ? [r] : [] }))
const since = computed(() => marketRates.value.map((r) => r.effective_from).sort().at(-1))
// four decimals: a message costs a fraction of a cent
const rateText = (micros: number) => (micros ? `USD ${(micros / 1_000_000).toFixed(4)}` : t('costsPage.free'))
</script>

<template>
  <SettingsFrame :title="t('costsPage.title')" :subtitle="t('costsPage.sub')" :feature="['reports', 'profit']" permission="analytics.reports.view" :dirty="f && canManage ? form.changes.value : undefined" :saving="busy === 'save'" :save-label="t('budget.save')" @save="save" @discard="form.reset(); attempted = false">
    <template #tabs><CostTabs /></template>
    <UiErrorState v-if="error && !budget" :message="t(loadError ? problemMessageKey(loadError.problem) : 'errors.generic')" :request-id="loadError?.problem.requestId" :retrying="status === 'pending'" support-to="/support" @retry="refresh()" />
    <template v-else-if="!budget || !f"><UiSkeleton class="h-32" /><UiSkeleton class="h-72" /></template>
    <template v-else>
      <UiAlert v-if="!canManage" tone="info">{{ t('budget.readOnly') }}</UiAlert>
      <SettingsCard :title="t('budget.month.title', { month: monthName })" padded>
        <template #actions><NuxtLink v-if="can('analytics.reports.view')" to="/reports/costs" class="text-indigo hover:underline">{{ t('costs.meter.details') }}</NuxtLink></template>
        <p class="flex flex-wrap items-baseline gap-x-2.5"><bdi class="font-display text-h1 font-bold tabular-nums">{{ usd(budget.spent_micros) }}</bdi><span class="text-caption" :class="tone === 'default' ? 'text-muted' : tone === 'warning' ? 'text-warning' : 'text-danger'">{{ [meter ? t('costs.estimate', { amount: formatLocalEstimate(meter.local_estimate.month, locale) }) : '', percent === null ? t('costs.meter.noBudget') : t(`costs.meter.budget.${tone}`, { p: num(percent), budget: usd(budget.monthly_micros ?? 0) })].filter(Boolean).join(' · ') }}</span></p>
        <template v-if="percent !== null">
          <div class="mt-3 h-1.5 overflow-hidden rounded-pill bg-surface-sunken" role="progressbar" :aria-label="t('budget.month.title', { month: monthName })" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="Math.min(100, percent)"><div class="h-full rounded-pill" :class="BAR[tone]" :style="{ width: `${Math.min(100, Math.max(percent ? 2 : 0, percent))}%` }" /></div>
          <div class="relative mt-1.5 h-4 text-caption text-muted" aria-hidden="true"><span class="absolute start-1/2 -translate-x-1/2 rtl:translate-x-1/2">50%</span><span class="absolute start-[80%] -translate-x-1/2 rtl:translate-x-1/2">80%</span><span class="absolute end-0">100%</span></div>
        </template>
      </SettingsCard>

      <SettingsCard :title="t('budget.monthly.title')" :description="t('costsPage.budgetSub')">
        <SettingsRow :label="t('budget.monthly.label')" auto>
          <template #hint>{{ t('costsPage.empty') }}<template v-if="egp(f.monthly)"> {{ egp(f.monthly) }}</template></template>
          <UiInput v-model="f.monthly" class="w-full md:w-36" :label="t('budget.monthly.label')" hide-label inputmode="decimal" dir="ltr" prefix="USD" :placeholder="t('costsPage.noBudget')" :disabled="!canManage" :error="errorOf('monthly')" />
        </SettingsRow>
        <SettingsRow v-if="budget.monthly_micros" :label="t('budget.alerts.title')" :hint="t('budget.alerts.note')" auto>
          <span class="flex flex-wrap gap-1.5"><UiChip v-for="level in ([50, 80, 100] as const)" :key="level" :tone="sent('total').includes(level) ? (level === 100 ? 'bad' : 'warn') : 'mute'" :icon="sent('total').includes(level) ? 'bell' : 'clock'">{{ t(sent('total').includes(level) ? 'budget.alerts.sent' : 'budget.alerts.waiting', { p: level }) }}</UiChip></span>
        </SettingsRow>
        <SettingsRow :label="t('budget.categories.toggle')" :hint="t('budget.categories.sub')" inline><UiSwitch v-model="f.perCategory" :label="t('budget.categories.toggle')" hide-label :disabled="!canManage" /></SettingsRow>
        <UiTable class="border-0" :caption="t('costsPage.kind')" :columns="columns" :rows="rows">
          <template #cell-kind="{ row }"><span class="font-medium">{{ t(`costs.category.${row.id}`) }}</span><span class="block text-caption font-normal text-muted">{{ t(`costsPage.what.${row.id}`) }}</span></template>
          <template #cell-spent="{ row }"><bdi>{{ usd(budget.spent_by_category[row.id] ?? 0) }}</bdi></template>
          <template #cell-limit="{ row }">
            <UiInput v-if="f.perCategory" v-model="f.categories[row.id]" class="ms-auto w-24 md:w-36" :label="t('costsPage.limitOf', { kind: t(`costs.category.${row.id}`) })" hide-label inputmode="decimal" dir="ltr" prefix="USD" :placeholder="t('costsPage.none')" :disabled="!canManage" :error="errorOf(row.id)" />
            <span v-else class="text-muted">{{ t('costsPage.none') }}</span>
          </template>
        </UiTable>
      </SettingsCard>

      <SettingsCard :title="t('budget.stop.title')">
        <SettingsRow :label="t('budget.stop.label')" :hint="t('budget.stop.sub')" inline><UiSwitch v-model="f.hardStop" :label="t('budget.stop.label')" hide-label :disabled="!canManage" /></SettingsRow>
        <p v-if="errorOf('hardStop')" class="px-4 py-2 text-caption text-danger" role="alert">{{ errorOf('hardStop') }}</p>
        <div class="grid gap-4 p-4 text-caption sm:grid-cols-2">
          <div v-for="k in (['stops', 'keeps'] as const)" :key="k">
            <p class="font-semibold">{{ t(`budget.stop.${k}`) }}</p>
            <ul class="mt-1.5 list-disc space-y-1 ps-4 text-muted"><li>{{ t(`budget.stop.${k}1`) }}</li><li>{{ t(`budget.stop.${k}2`) }}</li><li>{{ t(`budget.stop.${k}3`) }}</li></ul>
          </div>
        </div>
      </SettingsCard>
    </template>
    <template v-if="budget" #aside>
      <SettingsCard v-if="meter?.free_tier.length" :title="t('costs.meter.free')" :description="t('costsPage.freeSub', { n: num(meter.free_tier[0]!.allowance) })" padded>
        <ul class="flex flex-col gap-3 text-caption">
          <li v-for="n in meter.free_tier" :key="n.number_id"><p class="flex justify-between gap-3"><bdi class="min-w-0 truncate">{{ numberLabel(byId(n.number_id)) ?? t('costs.meter.number') }}</bdi><span class="shrink-0 font-medium tabular-nums">{{ t('costs.meter.freeValue', { left: num(n.remaining), all: num(n.allowance) }) }}</span></p><div class="mt-1.5 h-1 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><div class="h-full rounded-pill bg-indigo" :style="{ width: `${n.allowance ? (n.remaining / n.allowance) * 100 : 0}%` }" /></div></li>
        </ul>
      </SettingsCard>
      <SettingsCard v-if="rates.length" :title="t('costsPage.meta')" padded>
        <UiSelect v-model="market" class="mb-3" :label="t('costsPage.market')" hide-label :options="markets" />
        <SettingsFacts :facts="marketRates.map((r) => ({ label: t(`costs.category.${r.category}`), value: rateText(r.rate_micros) }))" />
        <p class="mt-2.5 text-caption text-muted">{{ t('costsPage.metaNote', { date: since ? formatDate(since, locale) : '' }) }} <a :href="helpUrl('pay-meta', locale)" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('setup.fees.how') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a></p>
      </SettingsCard>
      <SettingsCard v-if="meter?.by_source.length" :title="t('costsPage.where')" padded><SettingsFacts :facts="meter.by_source.map((s) => ({ label: t(`costs.source.${s.key}`), value: usd(s.month.cost_micros) }))" /></SettingsCard>
    </template>
  </SettingsFrame>
</template>
