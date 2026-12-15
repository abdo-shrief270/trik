<script setup lang="ts">
import type { components } from '~/types/api'
import { alertsSent, formatLocalEstimate, formatUsd, meterTone, microsToLocalMinor, numberLabel, spentPercent } from '../../../analytics/utils/reports'
import { BUDGET_CATEGORIES, budgetFormFrom, budgetPayload, budgetProblems, emptyBudgetForm, usdToMicros, type BudgetCategory } from '../../utils/messageBudget'

/**
 * Settings › WhatsApp costs & budget (#133, #134, #136): what was spent this month, a monthly budget with optional
 * caps per kind of message, the alerts at 50, 80 and 100%, and the switch that stops marketing campaigns when the
 * budget is spent. Everyone who sees reports can read it; owners and admins (`message_costs.budget.manage`) change it.
 */
type Budget = components['schemas']['MessageCostBudget']

const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, loaded: featuresLoaded } = useFeatures()
const { meter, refresh: refreshMeter } = useCostMeter()
const { byId } = useWhatsAppNumbers()
useHead({ title: () => `${t('settingsNav.messageCosts')} · ${t('brand.name')}` })

const canManage = computed(() => can('message_costs.budget.manage'))
const off = computed(() => featuresLoaded.value && !enabled('reports'))
const form = reactive(emptyBudgetForm())
const budget = ref<Budget | null>(null)

const { status, error, refresh } = useAsyncData(
  () => `message-budget:${session.workspaceId}`,
  async () => {
    const b = (await call(useApi().GET('/message-costs/budget', { params: inWorkspace() }))).data
    apply(b)
    return b
  },
  { watch: [() => session.workspaceId] },
)
function apply(b: Budget) {
  budget.value = b
  Object.assign(form, budgetFormFrom(b))
}
const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})

const attempted = ref(false)
const problems = computed(() => budgetProblems(form))
const errorOf = (f: 'monthly' | BudgetCategory | 'hardStop') => (problems.value[f] && (attempted.value || problems.value[f] !== 'hard-stop-needs-limit') ? t(`budget.problem.${problems.value[f]}`) : undefined)
const rate = computed(() => meter.value?.local_estimate.month.rate_per_usd ?? null)
const egp = (text: string) => {
  const micros = usdToMicros(text)
  return typeof micros === 'number' && micros > 0 && rate.value ? t('costs.estimate', { amount: formatLocalEstimate({ amount_minor: microsToLocalMinor(micros, rate.value), currency: 'EGP' }, locale.value) }) : undefined
}
const num = (n: number) => formatNumber(n, locale.value)
const percent = computed(() => spentPercent(budget.value?.spent_micros ?? 0, budget.value?.monthly_micros))
const tone = computed(() => meterTone(percent.value))
const BAR = { default: 'bg-indigo', warning: 'bg-warning', danger: 'bg-danger' } as const
const sent = computed(() => alertsSent(budget.value))
const monthName = computed(() => (budget.value?.month ? new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${budget.value.month}-01T12:00:00Z`)) : ''))

const saving = ref(false)
async function save() {
  attempted.value = true
  if (Object.keys(problems.value).length || saving.value) return
  saving.value = true
  try {
    const res = await call(useApi().PUT('/message-costs/budget', { params: inWorkspace(), body: budgetPayload(form) }))
    apply(res.data)
    attempted.value = false
    toast.success(t('budget.saved'))
    void refreshMeter()
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsFrame>
    <UiEmptyState v-if="off" icon="alert" :title="t('budget.unavailable.title')" :body="t('budget.unavailable.body')" />
    <div v-else-if="status === 'pending' && !budget" class="space-y-4" aria-busy="true"><UiSkeleton class="h-40 w-full !rounded-card" /><UiSkeleton class="h-64 w-full !rounded-card" /></div>
    <UiErrorState
      v-else-if="status === 'error' && !budget"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <form v-else-if="budget" class="space-y-6" novalidate @submit.prevent="save">
      <header>
        <h2 class="text-h2 font-display font-bold">{{ t('budget.title') }}</h2>
        <p class="mt-1 text-body text-muted">{{ t('budget.sub') }} <a :href="helpUrl('costs-and-budget', locale)" target="_blank" rel="noopener" class="font-semibold text-indigo hover:underline">{{ t('budget.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a></p>
      </header>

      <!-- this month, so far -->
      <UiCard :title="t('budget.month.title', { month: monthName })">
        <template #actions><UiButton variant="ghost" size="sm" to="/reports/costs">{{ t('costs.meter.details') }}<UiIcon name="chevronRight" :size="16" /></UiButton></template>
        <p class="font-display text-h1 font-bold tracking-[-0.02em] tabular-nums"><bdi>{{ formatUsd(budget.spent_micros, locale) }}</bdi></p>
        <p v-if="meter" class="mt-0.5 text-caption text-muted">{{ t('costs.estimate', { amount: formatLocalEstimate(meter.local_estimate.month, locale) }) }}</p>
        <template v-if="percent !== null">
          <p class="mt-4 text-sm" :class="{ 'font-semibold text-warning': tone === 'warning', 'font-semibold text-danger': tone === 'danger' }">{{ t(`costs.meter.budget.${tone}`, { p: num(percent), budget: formatUsd(budget.monthly_micros, locale) }) }}</p>
          <div class="mt-1.5 h-2 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-2 rounded-chip" :class="BAR[tone]" :style="{ width: `${Math.max(percent ? 2 : 0, percent)}%` }" /></div>
        </template>
        <p v-else class="mt-4 text-sm text-muted">{{ t('costs.meter.noBudget') }}</p>
        <ul v-if="meter?.free_tier.length" class="mt-5 space-y-1.5 border-t border-line pt-4 text-sm">
          <li class="text-caption font-semibold text-muted">{{ t('costs.meter.free') }}</li>
          <li v-for="f in meter.free_tier" :key="f.number_id" class="flex items-baseline justify-between gap-3">
            <span class="min-w-0 truncate text-muted"><bdi>{{ numberLabel(byId(f.number_id)) ?? t('costs.meter.number') }}</bdi></span><span class="tabular-nums">{{ t('costs.meter.freeValue', { left: num(f.remaining), all: num(f.allowance) }) }}</span>
          </li>
        </ul>
      </UiCard>

      <!-- the budget -->
      <UiCard :title="t('budget.monthly.title')" :description="t('budget.monthly.sub')">
        <div class="space-y-5">
          <UiInput v-model="form.monthly" class="max-w-xs" :label="t('budget.monthly.label')" inputmode="decimal" dir="ltr" suffix="USD" placeholder="50" :disabled="!canManage" :error="errorOf('monthly')" :hint="egp(form.monthly) ?? t('budget.monthly.hint')" />

          <UiSwitch v-model="form.perCategory" :label="t('budget.categories.toggle')" :description="t('budget.categories.sub')" :disabled="!canManage" />
          <div v-if="form.perCategory" class="grid gap-4 sm:grid-cols-2">
            <UiInput
              v-for="c in BUDGET_CATEGORIES" :key="c" v-model="form.categories[c]"
              :label="t(`costs.category.${c}`)" inputmode="decimal" dir="ltr" suffix="USD" :disabled="!canManage" :error="errorOf(c)"
              :hint="egp(form.categories[c]) ?? t(`budget.categories.hint.${c}`, { spent: formatUsd(budget.spent_by_category[c] ?? 0, locale) })"
            />
          </div>
        </div>
      </UiCard>

      <!-- alerts: fixed levels, said plainly, with what has already gone out this month -->
      <UiCard :title="t('budget.alerts.title')" :description="t('budget.alerts.sub')">
        <ul class="flex flex-wrap gap-2">
          <li v-for="level in [50, 80, 100]" :key="level">
            <UiBadge :tone="sent.includes(level) ? (level === 100 ? 'danger' : 'warning') : 'neutral'"><UiIcon :name="sent.includes(level) ? 'bell' : 'clock'" :size="13" />{{ t(sent.includes(level) ? 'budget.alerts.sent' : 'budget.alerts.waiting', { p: level }) }}</UiBadge>
          </li>
        </ul>
        <p class="mt-3 text-caption text-muted">{{ t('budget.alerts.note') }}</p>
      </UiCard>

      <!-- the hard stop: what it stops, and what it never stops -->
      <UiCard :title="t('budget.stop.title')">
        <UiSwitch v-model="form.hardStop" :label="t('budget.stop.label')" :description="t('budget.stop.sub')" :disabled="!canManage" />
        <p v-if="errorOf('hardStop')" class="mt-2 text-sm text-danger" role="alert">{{ errorOf('hardStop') }}</p>
        <div class="mt-4 grid gap-4 rounded-control bg-surface-sunken p-4 text-sm sm:grid-cols-2">
          <div>
            <p class="flex items-center gap-1.5 font-semibold"><UiIcon name="ban" :size="16" class="text-danger" />{{ t('budget.stop.stops') }}</p>
            <ul class="mt-2 list-disc space-y-1 ps-5 text-muted"><li>{{ t('budget.stop.stops1') }}</li><li>{{ t('budget.stop.stops2') }}</li><li>{{ t('budget.stop.stops3') }}</li></ul>
          </div>
          <div>
            <p class="flex items-center gap-1.5 font-semibold"><UiIcon name="check" :size="16" class="text-success" />{{ t('budget.stop.keeps') }}</p>
            <ul class="mt-2 list-disc space-y-1 ps-5 text-muted"><li>{{ t('budget.stop.keeps1') }}</li><li>{{ t('budget.stop.keeps2') }}</li><li>{{ t('budget.stop.keeps3') }}</li></ul>
          </div>
        </div>
      </UiCard>

      <div v-if="canManage" class="flex justify-end"><UiButton type="submit" :loading="saving">{{ t('budget.save') }}</UiButton></div>
      <p v-else class="text-sm text-muted">{{ t('budget.readOnly') }}</p>
    </form>
  </SettingsFrame>
</template>
