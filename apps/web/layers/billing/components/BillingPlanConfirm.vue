<script setup lang="ts">
import { billingErrorKey, isCouponProblem, money, planDifferences, planLabel, planPrice, subscriptionBody, type Interval, type Plan, type PlanChange, type Subscription } from '../utils/billing'

/**
 * S33's end panel: what choosing this plan means, before anything is sent: when it applies, the price from then on,
 * what changes. The exact amount due today comes from the API with the invoice, at the payment page (there is no
 * preview endpoint), so none is guessed here. The write goes through `useAttempt`: one call at a time, the same
 * Idempotency-Key when the same choice is retried after a network failure.
 */
const props = defineProps<{ sub: Subscription; plan: Plan; interval: Interval; change: PlanChange; coupon: string; used: number | null }>()
const emit = defineEmits<{ close: []; changed: []; 'coupon-refused': [string] }>()
const { t, locale } = useI18n()
const toast = useToast()
const startNow = ref(false)
const error = ref<string | null>(null)
const trialing = computed(() => props.sub.status === 'trialing')
const n = (v: number) => formatNumber(v, locale.value)
const name = computed(() => planLabel(props.plan, locale.value))
const when = computed(() => t(`billing.plans.confirm.when.${trialing.value && props.change === 'start' ? (startNow.value ? 'startNow' : 'trial') : props.change}`, { date: formatDate(trialing.value ? props.sub.trial?.ends_at : props.sub.term_ends_at, locale.value, 'long') }))
const price = computed(() => [
  { label: t(`settingsUi.billing.each.${props.interval}`, { plan: name.value }), value: money(planPrice(props.plan, props.interval), locale.value, props.plan.currency) },
  { label: t('settingsUi.billing.extra'), value: t('settingsUi.billing.extraOver', { price: money(props.plan.overage_price, locale.value, props.plan.currency), n: n(props.plan.included_orders) }) },
  { label: t('billing.coupon.label'), value: props.coupon.trim().toUpperCase(), ltr: true },
])
const LABEL = { included_orders: 'billing.usage.orders', seats: 'settingsUi.billing.seats', numbers: 'settingsUi.billing.numbers', daily_broadcast_limit: 'settingsUi.billing.campaigns' } as const
const differences = computed(() => (trialing.value && !props.sub.plan_chosen ? [] : planDifferences(props.sub.plan, props.plan)).map((d) => ({ label: t(LABEL[d.key]), value: t('settingsUi.billing.fromTo', { from: n(d.from), to: n(d.to) }) })))
/** A smaller plan than this period's orders: said before choosing, not after the invoice. */
const short = computed(() => (props.used !== null && props.change === 'downgrade' && props.used > props.plan.included_orders ? props.used - props.plan.included_orders : 0))

const choose = useAttempt(async (key: string, body: ReturnType<typeof subscriptionBody>) =>
  (await call(useApi().POST('/billing/subscription', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body }))).data)
async function submit() {
  error.value = null
  try {
    const res = await choose.run(subscriptionBody(props.plan.key, props.interval, props.coupon, trialing.value && startNow.value))
    if (!res) return // a call is already on its way
    if (res.checkout && goToCheckout(res.checkout)) return
    toast.success(t(res.charging ? 'billing.plans.done.charging' : `billing.plans.done.${props.change}`, { plan: name.value }))
    emit('changed')
  } catch (e) {
    if (e instanceof ApiError && isCouponProblem(e.problem)) emit('coupon-refused', t(billingErrorKey(e.problem)))
    else error.value = t(e instanceof ApiError ? billingErrorKey(e.problem) : 'errors.generic')
  }
}
</script>

<template>
  <UiEndPanel :title="t(`billing.plans.confirm.title.${change}`, { plan: name })" :subtitle="t('settingsUi.billing.from', { plan: planLabel(sub.plan, locale), interval: t(`billing.interval.${sub.interval}`) })" @close="emit('close')">
    <SettingsCard :title="t('settingsUi.billing.whenTitle')" :level="3" padded>
      <p class="text-caption">{{ when }}</p>
      <p v-if="change === 'upgrade'" class="mt-2 text-caption text-muted">{{ sub.payment_method ? t('settingsUi.billing.chargedNow', { method: [sub.payment_method.brand ?? sub.payment_method.gateway, sub.payment_method.last4].filter(Boolean).join(' ') }) : t('settingsUi.billing.amountLater') }}</p>
      <p v-if="coupon.trim() && change === 'upgrade'" class="mt-2 text-caption text-muted">{{ t('billing.coupon.notOnUpgrade') }}</p>
      <UiCheckbox v-if="trialing && change === 'start'" v-model="startNow" class="mt-3" :label="t('billing.plans.confirm.startNow')" :description="t('billing.plans.confirm.startNowHint')" />
    </SettingsCard>
    <SettingsCard :title="t('billing.plans.confirm.price')" :level="3" padded><SettingsFacts :facts="price" /></SettingsCard>
    <SettingsCard v-if="differences.length" :title="t('settingsUi.billing.changes')" :level="3" padded><SettingsFacts :facts="differences" /></SettingsCard>
    <UiAlert v-if="short" tone="warning">{{ t('settingsUi.billing.short', { used: n(used!), over: n(short), plan: name }) }}</UiAlert>
    <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
    <template #footer>
      <UiButton class="flex-1" :loading="choose.busy.value" data-confirm-plan @click="submit">{{ t(`billing.plans.confirm.submit.${trialing && change === 'start' && !startNow ? 'trial' : change}`) }}</UiButton>
      <UiButton variant="secondary" @click="emit('close')">{{ t('settingsUi.notNow') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
