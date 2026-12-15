<script setup lang="ts">
import { annualDiscount, annualSaving, billingErrorKey, canChoose, isCouponProblem, money, planChange, planLabel, planPrice, subscriptionBody, type Interval, type Plan, type Subscription } from '../utils/billing'

/**
 * The plan catalogue (#147, #148) and choosing one (#151): monthly or annual, a code (#292), and one confirmation
 * that says when the change applies and what is charged. The write goes through `useAttempt`: one call at a time,
 * the same Idempotency-Key when the same choice is retried after a network failure, a new one when it changes.
 */
const props = defineProps<{ sub: Subscription | null; plans: Plan[]; canManage: boolean; loading: boolean; failed: boolean }>()
const emit = defineEmits<{ changed: []; retry: [] }>()
const { t, locale } = useI18n()
const toast = useToast()

const interval = ref<Interval>(props.sub && props.sub.status !== 'trialing' ? props.sub.interval : 'month')
watch(() => props.sub?.interval, (v) => { if (v && props.sub?.status !== 'trialing') interval.value = v })
const discount = computed(() => annualDiscount(props.plans))
const intervals = computed(() => [
  { value: 'month', label: t('billing.plans.monthly') },
  { value: 'year', label: discount.value ? t('billing.plans.annualSave', { n: formatNumber(discount.value, locale.value) }) : t('billing.plans.annual') },
])
const n = (v: number) => formatNumber(v, locale.value)
const egp = (v: number, plan: Plan) => money(v, locale.value, plan.currency)
const change = (plan: Plan) => planChange(props.sub, plan, interval.value)

const coupon = ref('')
const couponError = ref<string | undefined>()
watch(coupon, () => { couponError.value = undefined })

// the confirmation
const picked = ref<Plan | null>(null)
const open = computed({ get: () => picked.value !== null, set: (v) => { if (!v) picked.value = null } })
const startNow = ref(false)
const error = ref<string | null>(null)
const pickedChange = computed(() => (picked.value ? change(picked.value) : 'start'))
const trialing = computed(() => props.sub?.status === 'trialing')
function pick(plan: Plan) {
  picked.value = plan
  startNow.value = false
  error.value = null
}

const choose = useAttempt(async (key: string, body: ReturnType<typeof subscriptionBody>) =>
  (await call(useApi().POST('/billing/subscription', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body }))).data)

async function submit() {
  const plan = picked.value
  if (!plan) return
  error.value = null
  try {
    const res = await choose.run(subscriptionBody(plan.key, interval.value, coupon.value, trialing.value && startNow.value))
    if (!res) return // a call is already on its way
    if (res.checkout && goToCheckout(res.checkout)) return
    picked.value = null
    toast.success(t(res.charging ? 'billing.plans.done.charging' : `billing.plans.done.${pickedChange.value}`, { plan: planLabel(plan, locale.value) }))
    emit('changed')
  } catch (e) {
    if (e instanceof ApiError && isCouponProblem(e.problem)) {
      couponError.value = t(billingErrorKey(e.problem))
      picked.value = null
      await nextTick()
      document.getElementById('billing-coupon')?.querySelector('input')?.focus()
    } else {
      error.value = t(e instanceof ApiError ? billingErrorKey(e.problem) : 'errors.generic')
    }
  }
}
</script>

<template>
  <UiCard id="plans" :title="t('billing.plans.title')" :description="t('billing.plans.sub')">
    <template #help><UiHelp :title="t('help.billingPlans.title')" :text="t('help.billingPlans.body')" :href="helpUrl('billing-plans', locale)" /></template>
    <template v-if="plans.length" #actions><UiSegmented v-model="interval" size="sm" :label="t('billing.plans.intervalLabel')" :options="intervals" /></template>

    <div v-if="loading && !plans.length" class="grid gap-3 lg:grid-cols-3" aria-busy="true"><UiSkeleton v-for="i in 3" :key="i" class="h-64 w-full !rounded-card" /></div>
    <UiErrorState v-else-if="failed || !plans.length" compact :message="t('billing.plans.failed')" @retry="emit('retry')" />
    <template v-else>
      <UiAlert v-if="sub?.status === 'past_due'" tone="warning" class="mb-4">{{ t('billing.errors.billing-past-due') }}</UiAlert>
      <ul class="grid gap-3 lg:grid-cols-3">
        <li
          v-for="plan in plans" :key="plan.key"
          class="flex flex-col rounded-card border p-4"
          :class="['current', 'keep'].includes(change(plan)) ? 'border-indigo bg-indigo-soft/40' : 'border-line'"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-display text-title font-bold"><bdi>{{ planLabel(plan, locale) }}</bdi></h3>
            <UiBadge v-if="['current', 'keep'].includes(change(plan))" tone="indigo">{{ t('billing.plans.current') }}</UiBadge>
            <UiBadge v-else-if="change(plan) === 'pending'" tone="warning">{{ t('billing.plans.pending') }}</UiBadge>
          </div>
          <p class="mt-2">
            <span class="font-display text-h2 font-bold tabular-nums"><bdi>{{ egp(planPrice(plan, interval), plan) }}</bdi></span>
            <span class="text-caption text-muted"> {{ t(`billing.per.${interval}`) }}</span>
          </p>
          <p class="min-h-5 text-caption text-success">
            <template v-if="interval === 'year' && annualSaving(plan) > 0">{{ t('billing.plans.saving', { amount: egp(annualSaving(plan), plan) }) }}</template>
          </p>
          <ul class="mt-3 flex flex-1 flex-col gap-2 text-sm">
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-indigo" /><span>{{ t('billing.plans.orders', { n: n(plan.included_orders) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-indigo" /><span>{{ t('billing.plans.overage', { price: egp(plan.overage_price, plan) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-indigo" /><span>{{ t(`billing.plans.seats.${pluralForm(plan.seats, locale)}`, { n: n(plan.seats) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-indigo" /><span>{{ t(`billing.plans.numbers.${pluralForm(plan.numbers, locale)}`, { n: n(plan.numbers) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-indigo" /><span>{{ t('billing.plans.broadcast', { n: n(plan.daily_broadcast_limit) }) }}</span></li>
          </ul>
          <UiButton
            v-if="canManage" class="mt-4" block
            :variant="change(plan) === 'upgrade' || change(plan) === 'start' ? 'primary' : 'secondary'"
            :disabled="!canChoose(change(plan), sub?.status)"
            :aria-label="t(`billing.plans.action.${change(plan)}`) + ' · ' + planLabel(plan, locale)"
            @click="pick(plan)"
          >{{ t(`billing.plans.action.${change(plan)}`) }}</UiButton>
        </li>
      </ul>

      <div class="mt-5 grid gap-4 md:grid-cols-2 md:items-start">
        <div v-if="canManage" id="billing-coupon">
          <UiInput v-model="coupon" :label="t('billing.coupon.field')" :hint="t('billing.coupon.hint')" :error="couponError" dir="ltr" autocomplete="off" />
        </div>
        <p class="text-caption leading-relaxed text-muted">{{ t(canManage ? 'billing.plans.proration' : 'billing.ownerOnly') }}</p>
      </div>
    </template>

    <UiModal v-model="open" :title="picked ? t(`billing.plans.confirm.title.${pickedChange}`, { plan: picked.name }) : ''">
      <template v-if="picked">
        <dl class="grid gap-3 text-body">
          <div class="flex flex-wrap justify-between gap-2"><dt class="text-muted">{{ t('billing.plans.confirm.plan') }}</dt><dd class="font-semibold"><bdi>{{ picked.name }}</bdi> · {{ t(`billing.interval.${interval}`) }}</dd></div>
          <div class="flex flex-wrap justify-between gap-2"><dt class="text-muted">{{ t('billing.plans.confirm.price') }}</dt><dd class="font-semibold"><bdi>{{ egp(planPrice(picked, interval), picked) }}</bdi> {{ t(`billing.per.${interval}`) }}</dd></div>
          <div v-if="coupon.trim()" class="flex flex-wrap justify-between gap-2"><dt class="text-muted">{{ t('billing.coupon.label') }}</dt><dd><bdi class="font-mono" dir="ltr">{{ coupon.trim().toUpperCase() }}</bdi></dd></div>
        </dl>
        <p class="mt-4 text-body leading-relaxed">{{ t(`billing.plans.confirm.when.${trialing && pickedChange === 'start' ? (startNow ? 'startNow' : 'trial') : pickedChange}`, { date: formatDate(trialing ? sub?.trial?.ends_at : sub?.term_ends_at, locale, 'long') }) }}</p>
        <p v-if="coupon.trim() && pickedChange === 'upgrade'" class="mt-2 text-caption text-muted">{{ t('billing.coupon.notOnUpgrade') }}</p>
        <UiCheckbox v-if="trialing && pickedChange === 'start'" v-model="startNow" class="mt-4" :label="t('billing.plans.confirm.startNow')" :description="t('billing.plans.confirm.startNowHint')" />
        <UiAlert v-if="error" tone="danger" live="assertive" class="mt-4">{{ error }}</UiAlert>
      </template>
      <template #footer>
        <UiButton variant="ghost" @click="picked = null">{{ t('billing.plans.confirm.back') }}</UiButton>
        <UiButton :loading="choose.busy.value" @click="submit">{{ t(`billing.plans.confirm.submit.${trialing && pickedChange === 'start' && !startNow ? 'trial' : pickedChange}`) }}</UiButton>
      </template>
    </UiModal>
  </UiCard>
</template>
