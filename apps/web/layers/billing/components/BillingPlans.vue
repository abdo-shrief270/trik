<script setup lang="ts">
import { annualDiscount, annualSaving, canChoose, money, planChange, planLabel, planPrice, type Interval, type Plan, type Subscription } from '../utils/billing'

/**
 * S33, the plans side by side (#147, #148) and choosing one (#151): monthly or annual, and a code (#292). The end
 * panel (BillingPlanConfirm) says when the change applies and what is charged. The write goes through `useAttempt`: one call at a time,
 * the same Idempotency-Key when the same choice is retried after a network failure, a new one when it changes.
 */
const props = defineProps<{ sub: Subscription | null; plans: Plan[]; canManage: boolean; loading: boolean; failed: boolean }>()
const emit = defineEmits<{ retry: [] }>()
const { t, locale } = useI18n()

const interval = ref<Interval>(props.sub && props.sub.status !== 'trialing' ? props.sub.interval : 'month')
watch(() => props.sub?.interval, (v) => { if (v && props.sub?.status !== 'trialing') interval.value = v })
watch(interval, () => { picked.value = null })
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

const picked = defineModel<Plan | null>('picked', { default: null })
defineExpose({
  coupon,
  interval,
  change,
  /** The API refused the code: say so on its field and put the keyboard there. */
  async refuseCoupon(message: string) {
    couponError.value = message
    await nextTick()
    document.getElementById('billing-coupon')?.querySelector('input')?.focus()
  },
})
</script>

<template>
  <SettingsCard id="plans" :title="t('settingsUi.billing.compare')" :description="t('billing.plans.sub')" padded>
    <template #actions><UiHelp :title="t('help.billingPlans.title')" :text="t('help.billingPlans.body')" :href="helpUrl('billing-plans', locale)" /><UiSegmented v-if="plans.length" v-model="interval" size="sm" :label="t('billing.plans.intervalLabel')" :options="intervals" /></template>

    <div v-if="loading && !plans.length" class="grid gap-3 lg:grid-cols-3" aria-busy="true"><UiSkeleton v-for="i in 3" :key="i" class="h-64 w-full !rounded-card" /></div>
    <UiErrorState v-else-if="failed || !plans.length" compact :message="t('billing.plans.failed')" @retry="emit('retry')" />
    <template v-else>
      <UiAlert v-if="sub?.status === 'past_due'" tone="warning" class="mb-4">{{ t('billing.errors.billing-past-due') }}</UiAlert>
      <ul class="grid gap-3 lg:grid-cols-3">
        <li
          v-for="plan in plans" :key="plan.key"
          class="flex flex-col rounded-card border p-4"
          :class="picked?.key === plan.key ? 'border-indigo shadow-focus' : 'border-line'"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-display text-title font-bold"><bdi>{{ planLabel(plan, locale) }}</bdi></h3>
            <UiChip v-if="picked?.key === plan.key" tone="info">{{ t('settingsUi.billing.chosen') }}</UiChip>
            <UiChip v-else-if="['current', 'keep'].includes(change(plan))">{{ t('billing.plans.current') }}</UiChip>
            <UiChip v-else-if="change(plan) === 'pending'" tone="warn">{{ t('billing.plans.pending') }}</UiChip>
          </div>
          <p class="mt-2">
            <span class="font-display text-h2 font-bold tabular-nums"><bdi>{{ egp(planPrice(plan, interval), plan) }}</bdi></span>
            <span class="ms-1 text-caption text-muted">{{ t(`billing.per.${interval}`) }}</span>
          </p>
          <p class="min-h-5 text-caption text-success">
            <template v-if="interval === 'year' && annualSaving(plan) > 0">{{ t('billing.plans.saving', { amount: egp(annualSaving(plan), plan) }) }}</template>
          </p>
          <ul class="mt-3 flex flex-1 flex-col gap-2">
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" /><span>{{ t('billing.plans.orders', { n: n(plan.included_orders) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" /><span>{{ t('billing.plans.overage', { price: egp(plan.overage_price, plan) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" /><span>{{ t(`billing.plans.seats.${pluralForm(plan.seats, locale)}`, { n: n(plan.seats) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" /><span>{{ t(`billing.plans.numbers.${pluralForm(plan.numbers, locale)}`, { n: n(plan.numbers) }) }}</span></li>
            <li class="flex gap-2"><UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" /><span>{{ t('billing.plans.broadcast', { n: n(plan.daily_broadcast_limit) }) }}</span></li>
          </ul>
          <UiButton
            v-if="canManage" class="mt-4" block
                        :aria-pressed="picked?.key === plan.key"
            :variant="picked?.key !== plan.key && (change(plan) === 'upgrade' || change(plan) === 'start') ? 'primary' : 'secondary'"
            :disabled="!canChoose(change(plan), sub?.status)"
            :data-plan="plan.key"
            :aria-label="t(`billing.plans.action.${change(plan)}`) + ' · ' + planLabel(plan, locale)"
            @click="picked = plan"
          ><UiIcon v-if="picked?.key === plan.key" name="check" :size="16" />{{ t(picked?.key === plan.key ? 'settingsUi.billing.chosen' : `billing.plans.action.${change(plan)}`) }}</UiButton>
        </li>
      </ul>

      <div class="mt-5 grid gap-4 md:grid-cols-2 md:items-start">
        <div v-if="canManage" id="billing-coupon">
          <UiInput v-model="coupon" :label="t('billing.coupon.field')" :hint="t('billing.coupon.hint')" :error="couponError" dir="ltr" autocomplete="off" />
        </div>
        <p class="text-caption leading-relaxed text-muted">{{ t(canManage ? 'billing.plans.proration' : 'billing.ownerOnly') }}</p>
      </div>
    </template>
  </SettingsCard>
</template>
