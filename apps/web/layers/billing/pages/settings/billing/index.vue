<script setup lang="ts">
import { mayOrganisationBilling, type Plan, type Usage } from '../../../utils/billing'

/**
 * Settings › Billing (#147–#153, #292, #371): the plan and what it means today, this period's usage, the plans to
 * choose from, invoices and the data export. Owners manage; admins and read-only members read. Where billing is not
 * on for the workspace yet the page says so (the API answers 404).
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can, loaded } = usePermissions()
const { enabled } = useFeatures()
const { sub, status, problem, refresh, canManage } = useBilling()
useHead({ title: () => `${t('settingsNav.billing')} · ${t('brand.name')}` })

const mayView = computed(() => can('billing.subscription.view'))
const off = computed(() => !enabled('billing') || problem.value?.status === 404)

const plans = ref<Plan[]>([])
const plansState = ref<'loading' | 'ok' | 'failed'>('loading')
async function loadPlans() {
  plansState.value = 'loading'
  try {
    plans.value = (await call(useApi().GET('/billing/plans'))).data
    plansState.value = 'ok'
  } catch {
    plansState.value = 'failed'
  }
}
const usage = ref<Usage | null>(null)
const usageState = ref<'loading' | 'ok' | 'failed'>('loading')
async function loadUsage() {
  if (!sub.value) return
  usageState.value = 'loading'
  try {
    usage.value = (await call(useApi().GET('/billing/usage', { params: inWorkspace() }))).data
    usageState.value = 'ok'
  } catch {
    usageState.value = 'failed'
  }
}
onMounted(loadPlans)
watch(() => [session.workspaceId, !!sub.value], () => { usage.value = null; void loadUsage() }, { immediate: true })

const invoices = ref<{ reload: () => void } | null>(null)
async function changed() {
  await refresh()
  void loadUsage()
  invoices.value?.reload()
}

// Back from a checkout: the payment is settled by the gateway's webhook, so the plan may take a moment to change.
const route = useRoute()
const returned = computed(() => (route.query.paid === '1' ? 'paid' : route.query.paid === '0' ? 'failed' : null))
let poll: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  if (!returned.value) return
  let tries = 0
  poll = setInterval(() => { if (++tries > 5) clearInterval(poll); else void changed() }, 3000)
})
onBeforeUnmount(() => clearInterval(poll))

// the organisation's billing page, for its owners and its billing role
const organisation = computed(() => session.organizations.find((o) => o.id && o.id === session.workspace?.organization_id) ?? null)
const orgBilling = computed(() => mayOrganisationBilling(organisation.value?.role))
</script>

<template>
  <SettingsFrame>
    <header>
      <h2 class="flex items-center gap-1 text-2xl font-bold">{{ t('billing.title') }}<UiHelp :title="t('help.billing.title')" :text="t('help.billing.body')" :href="helpUrl('billing', locale)" /></h2>
      <p class="mt-1 text-body text-muted">{{ t('billing.sub') }}</p>
    </header>

    <div class="mt-6 flex flex-col gap-4">
      <UiAlert v-if="returned === 'paid'" tone="success" :title="t('billing.returned.paidTitle')">{{ t('billing.returned.paidBody') }}</UiAlert>
      <UiAlert v-else-if="returned === 'failed'" tone="warning" :title="t('billing.returned.failedTitle')">{{ t('billing.returned.failedBody') }}</UiAlert>

      <UiEmptyState v-if="loaded && !mayView" icon="eyeOff" :title="t('billing.denied.title')" :body="t('billing.denied.body')" />
      <div v-else-if="status === 'pending' && !sub || !loaded" aria-busy="true" class="flex flex-col gap-4"><UiSkeleton class="h-56 w-full !rounded-card" /><UiSkeleton class="h-64 w-full !rounded-card" /></div>
      <UiEmptyState v-else-if="off" icon="info" :title="t('billing.off.title')" :body="t('billing.off.body')" />
      <UiErrorState v-else-if="problem || !sub" :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" :request-id="problem?.problem.requestId" support-to="/support" @retry="refresh()" />
      <template v-else>
        <BillingPlanCard :sub="sub" :plans="plans" :can-manage="canManage" @changed="changed" />
        <BillingUsageCard :usage="usage" :loading="usageState === 'loading'" :failed="usageState === 'failed'" @retry="loadUsage" />
        <BillingPlans :sub="sub" :plans="plans" :can-manage="canManage" :loading="plansState === 'loading'" :failed="plansState === 'failed'" @changed="changed" @retry="loadPlans" />
        <BillingInvoices ref="invoices" :can-manage="canManage" />
        <BillingExports v-if="can('billing.exports.create')" />
        <UiCard v-if="orgBilling" :title="t('billing.org.title')" :description="t('billing.org.linkSub', { name: organisation?.name ?? '' })">
          <UiButton variant="secondary" to="/settings/organisation/billing">{{ t('billing.org.open') }}<UiIcon name="chevronRight" :size="16" /></UiButton>
        </UiCard>
      </template>
    </div>
  </SettingsFrame>
</template>
