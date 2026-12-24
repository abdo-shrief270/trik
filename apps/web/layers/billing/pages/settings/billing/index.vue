<script setup lang="ts">
import { canCancel, cancelDate, mayOrganisationBilling, money, overageBody, planLabel, type OverageMode } from '../../../utils/billing'

/**
 * S7, Settings › Billing (#147–#153, #292, #371): the plan and what it means today, this period's usage, what
 * happens past the included orders, the plans, invoices (one opens in the end panel) and the data export. Owners
 * manage; admins and read-only members read. Prices and limits come only from the API.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can, loaded } = usePermissions()
const { sub, status, problem, refresh, canManage } = useBilling()
const explain = useBillingError()
const { busy, run } = useSettingsAction()
useHead({ title: () => `${t('settingsNav.billing')} · ${t('brand.name')}` })

const { plans, plansState, loadPlans, usage, usageState, loadUsage } = useBillingOffer(() => !!sub.value)
const invoices = useTemplateRef<{ reload: () => void; rows: import('../../../utils/billing').Invoice[] }>('invoices')
async function changed() {
  await refresh()
  void loadUsage()
  invoices.value?.reload()
}

// Back from a checkout: only the API knows whether it was paid (never the address)
const route = useRoute()
const router = useRouter()
const { state: checkout, slow, stopped, payment, check } = useCheckoutReturn(() => void changed())

// ---- one invoice in the end panel (?invoice=…, so emails can link to it)
const openId = computed(() => (typeof route.query.invoice === 'string' ? route.query.invoice : null))
const panel = ref(false)
watch(openId, (id) => { panel.value = id !== null }, { immediate: true })
watch(() => session.workspaceId, () => { if (openId.value) closeInvoice() }) // it belongs to the workspace just left
const closeInvoice = () => void router.replace({ query: { ...route.query, invoice: undefined } })
watch(panel, (v) => { if (!v && openId.value) closeInvoice() })

// ---- past the included orders
const overage = useSettingsDraft(() => (sub.value?.overage ? { mode: sub.value.overage.mode as OverageMode, cap: sub.value.overage.cap == null ? '' : String(sub.value.overage.cap) } : null))
const modes = computed(() => {
  const u = usage.value
  const price = sub.value ? money(sub.value.plan.overage_price, locale.value, sub.value.plan.currency) : ''
  return [
    { value: 'allow' as const, label: t('settingsUi.billing.allow'), hint: `${t('settingsUi.billing.allowHint', { price, plan: sub.value ? planLabel(sub.value.plan, locale.value) : '' })}${u && !u.trial && u.forecast > u.included ? ` ${t('settingsUi.billing.allowForecast', { amount: money(u.forecast_overage_amount, locale.value, u.currency) })}` : ''}` },
    { value: 'cap' as const, label: t('settingsUi.billing.cap'), hint: t('settingsUi.billing.capHint') },
    { value: 'block' as const, label: t('settingsUi.billing.block'), hint: t('settingsUi.billing.blockHint') },
  ]
})
const capError = ref<string>()
watch(() => overage.draft.value?.cap, () => { capError.value = undefined })
const overageDirty = computed(() => (overage.draft.value?.mode !== 'cap' ? overage.changed.value.filter((k) => k === 'mode').length : overage.changes.value))
async function saveOverage() {
  const d = overage.draft.value
  const body = d && overageBody(d.mode, d.cap)
  if (!body) {
    capError.value = t('settingsUi.billing.capError')
    await nextTick()
    return void focusFirstInvalid()
  }
  if (await run('overage', async () => {
    sub.value = (await call(useApi().PUT('/billing/overage', { params: inWorkspace(), body }))).data
    overage.commit({ mode: body.mode, cap: body.cap == null ? '' : String(body.cap) })
  }, t('settingsUi.saved'), (e) => explain(e))) void loadUsage()
}

const orgBilling = computed(() => mayOrganisationBilling(session.organizations.find((o) => o.id && o.id === session.workspace?.organization_id)?.role))
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('billing.sub')" feature="billing" permission="billing.subscription.view" panel :aside-label="t('billing.invoices.one')" :dirty="canManage && sub ? overageDirty : undefined" :saving="busy === 'overage'" @save="saveOverage" @discard="overage.reset()">
    <div role="status" class="empty:hidden" data-checkout>
      <UiAlert v-if="checkout === 'checking'" tone="info" :title="t('billing.returned.checkingTitle')">{{ t(stopped ? 'billing.returned.stoppedBody' : slow ? 'billing.returned.slowBody' : 'billing.returned.checkingBody') }}<template v-if="slow" #action><UiButton size="sm" variant="secondary" @click="check">{{ t('billing.returned.again') }}</UiButton></template></UiAlert>
      <UiAlert v-else-if="checkout === 'paid'" tone="success" :title="t('billing.returned.paidTitle')">{{ payment ? t('billing.returned.paidAmount', { amount: money(payment.amount, locale, payment.currency) }) : '' }} {{ t('billing.returned.paidBody') }}</UiAlert>
      <UiAlert v-else-if="checkout === 'failed'" tone="warning" :title="t('billing.returned.failedTitle')">{{ t('billing.returned.failedBody') }}</UiAlert>
      <UiAlert v-else-if="checkout === 'unknown'" tone="warning" :title="t('billing.returned.unknownTitle')">{{ t('billing.returned.unknownBody') }}</UiAlert>
    </div>

    <UiProblemState v-if="problem?.status === 404" kind="hidden" :title="t('billing.off.title')" :body="t('billing.off.body')" />
    <UiErrorState v-else-if="problem" :message="t(problemMessageKey(problem.problem))" :request-id="problem.problem.requestId" support-to="/support" @retry="refresh()" />
    <div v-else-if="!sub || !loaded" :aria-busy="status === 'pending'" class="flex flex-col gap-4"><UiSkeleton class="h-56 w-full !rounded-card" /><UiSkeleton class="h-64 w-full !rounded-card" /></div>
    <template v-else>
      <BillingPlanCard :sub="sub" :plans="plans" :can-manage="canManage" @changed="changed" />
      <BillingUsageCard :usage="usage" :loading="usageState === 'loading'" :failed="usageState === 'failed'" @retry="loadUsage" />
      <SettingsCard v-if="overage.draft.value" id="overage" :title="t('settingsUi.billing.past')" :description="t('settingsUi.billing.pastSub')">
        <div class="p-4"><SettingsChoice v-model="overage.draft.value.mode" :label="t('settingsUi.billing.past')" :options="modes" :disabled="!canManage" /></div>
        <SettingsRow v-if="overage.draft.value.mode === 'cap'" :label="t('settingsUi.billing.capField')" :hint="t('settingsUi.billing.capFieldHint')" auto>
          <UiInput v-model="overage.draft.value.cap" class="md:w-40" inputmode="numeric" dir="ltr" :label="t('settingsUi.billing.capField')" hide-label :disabled="!canManage" :error="capError" />
        </SettingsRow>
        <UiAlert v-if="usage?.overage?.confirmations_stopped" tone="warning" class="m-4">{{ t('settingsUi.billing.stopped', { n: formatNumber(usage.overage.held_back, locale) }, usage.overage.held_back) }}</UiAlert>
      </SettingsCard>
      <BillingPlanTable :sub="sub" :plans="plans" :can-manage="canManage" :loading="plansState === 'loading'" :failed="plansState === 'failed'" @retry="loadPlans" />
      <BillingInvoices ref="invoices">
        <template v-if="orgBilling" #footer>{{ t('settingsUi.billing.allBrands') }} <NuxtLink to="/settings/organisation#invoices" class="text-indigo hover:underline">{{ t('settingsNav.organisation') }}</NuxtLink></template>
      </BillingInvoices>
      <BillingExports v-if="can('billing.exports.create')" />
      <SettingsCard v-if="canManage && canCancel(sub)" tone="danger" :title="t('settingsUi.workspace.danger')">
        <SettingsRow :label="t('billing.cancel.action')" :hint="t('settingsUi.billing.cancelHint', { date: formatDate(cancelDate(sub), locale, 'long') })"><UiButton variant="danger-quiet" to="/settings/billing/plan?cancel=1">{{ t('billing.cancel.action') }}</UiButton></SettingsRow>
      </SettingsCard>
    </template>
    <template v-if="openId && sub" #aside><BillingInvoicePanel :id="openId" :listed="invoices?.rows.find((r) => r.id === openId)" :can-pay="canManage" @close="closeInvoice" /></template>
  </SettingsFrame>
</template>
