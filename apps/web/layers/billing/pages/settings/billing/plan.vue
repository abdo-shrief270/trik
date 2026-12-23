<script setup lang="ts">
import type BillingPlans from '../../../components/BillingPlans.vue'
import { canCancel, canChoose, planLabel, type Plan } from '../../../utils/billing'

/** S33: compare the plans, choose one (the end panel says what it means), or cancel (`?cancel=1`). Owners only. */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const { sub, problem, refresh, canManage } = useBilling()
const { plans, plansState, loadPlans, usage } = useBillingOffer(() => !!sub.value)
useHead({ title: () => `${t('settingsUi.billing.change')} · ${t('brand.name')}` })

const picked = ref<Plan | null>(null)
const panel = ref(false)
const cards = useTemplateRef<InstanceType<typeof BillingPlans>>('cards')
const session = useSessionStore()
watch(() => session.workspaceId, () => { picked.value = null }) // never one workspace's choice confirmed for another
watch(picked, (p) => { panel.value = p !== null })
watch(panel, (v) => { if (!v) picked.value = null })
// arriving from the table: that plan and interval, already picked
watch([plans, cards], async ([list, c]) => {
  if (!c || !list.length || typeof route.query.plan !== 'string') return
  if (route.query.interval === 'year' || route.query.interval === 'month') c.interval = route.query.interval
  await nextTick()
  const plan = list.find((p) => p.key === route.query.plan)
  if (plan && canChoose(c.change(plan), sub.value?.status)) picked.value = plan
  void router.replace({ query: { ...route.query, plan: undefined, interval: undefined } })
})
const cancelling = computed(() => route.query.cancel === '1' && !!sub.value && canCancel(sub.value))
const stopCancelling = () => void router.replace({ query: {} })
async function done() {
  picked.value = null
  await refresh()
  await navigateTo('/settings/billing')
}
function refused(message: string) {
  picked.value = null
  void cards.value?.refuseCoupon(message)
}
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :title="t('settingsUi.billing.change')" back="/settings/billing" :back-label="t('settingsNav.billing')" wide panel feature="billing" permission="billing.subscription.manage" :aside-label="t('billing.plans.confirm.plan')">
    <template #actions>
      <span v-if="sub?.status === 'active'" class="text-caption text-muted max-md:hidden">{{ planLabel(sub.plan, locale) }} · {{ t(sub.cancel_at_period_end ? 'settingsUi.billing.ends' : 'settingsUi.billing.renews', { date: formatDate(sub.term_ends_at, locale, 'medium') }) }}</span>
      <UiButton class="max-md:hidden" variant="secondary" to="/settings/billing">{{ t('settingsUi.billing.back') }}</UiButton>
    </template>
    <UiErrorState v-if="problem" :message="t(problemMessageKey(problem.problem))" :request-id="problem.problem.requestId" @retry="refresh()" />
    <UiSkeleton v-else-if="!sub" class="h-80 w-full !rounded-card" />
    <template v-else>
      <BillingCancel v-if="cancelling" :sub="sub" @close="stopCancelling" @changed="done" />
      <BillingPlans ref="cards" v-model:picked="picked" :sub="sub" :plans="plans" :can-manage="canManage" :loading="plansState === 'loading'" :failed="plansState === 'failed'" @retry="loadPlans" />
    </template>
    <template v-if="picked && sub && cards" #aside>
      <BillingPlanConfirm :key="`${picked.key}-${cards.interval}`" :sub="sub" :plan="picked" :interval="cards.interval" :change="cards.change(picked)" :coupon="cards.coupon" :used="usage?.used ?? null" @close="picked = null" @changed="done" @coupon-refused="refused" />
    </template>
  </SettingsFrame>
</template>
