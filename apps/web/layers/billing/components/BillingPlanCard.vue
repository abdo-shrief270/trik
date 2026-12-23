<script setup lang="ts">
import { cancelDate, couponLine, money, planLabel, statusLine, statusTone, type Plan, type Subscription } from '../utils/billing'

/**
 * The current plan (#151): the status in plain words, the trial's days, the period, a change waiting for the end of
 * the term, a cancellation (with Resume), the code in use, credit, the open invoice and the saved payment method.
 * Owners get the actions; everyone else with `billing.subscription.view` reads.
 */
const props = defineProps<{ sub: Subscription; canManage: boolean; plans?: Plan[] }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const explain = useBillingError()
const { pay, paying } = usePayInvoice()

const date = (iso?: string | null) => formatDate(iso, locale.value, 'long')
const line = computed(() => statusLine(props.sub))
const trialing = computed(() => props.sub.status === 'trialing' && !!props.sub.trial)
const showsPrice = computed(() => !trialing.value || props.sub.plan_chosen)
const price = computed(() => money(props.sub.interval === 'year' ? props.sub.plan.annual_price : props.sub.plan.monthly_price, locale.value, props.sub.plan.currency))
const coupon = computed(() => (props.sub.coupon ? couponLine(props.sub.coupon, locale.value) : null))
const planName = (key: string) => (() => { const p = props.plans?.find((x) => x.key === key); return p ? planLabel(p, locale.value) : key })()
const ended = computed(() => props.sub.status === 'cancelled' || props.sub.status === 'expired')

const busy = ref<'resume' | 'method' | null>(null)
async function resume() {
  if (busy.value) return
  busy.value = 'resume'
  try {
    await call(useApi().POST('/billing/subscription/resume', { params: inWorkspace() }))
    toast.success(t('billing.resume.done'))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busy.value = null
    emit('changed')
  }
}
async function removeMethod() {
  const method = props.sub.payment_method
  if (!method || busy.value) return
  const ok = await confirm({ title: t('billing.method.removeTitle'), body: t('billing.method.removeBody'), confirmLabel: t('billing.method.remove'), tone: 'danger' })
  if (!ok) return
  busy.value = 'method'
  try {
    await call(useApi().DELETE('/billing/payment-methods/{method}', { params: { ...inWorkspace(), path: { method: method.id } } }))
    toast.success(t('billing.method.removed'))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busy.value = null
    emit('changed')
  }
}
</script>

<template>
  <SettingsCard id="plan" :title="t('billing.plan.title')">
    <template #actions><UiHelp :title="t('help.billing.title')" :text="t('help.billing.body')" :href="helpUrl('billing', locale)" /><UiChip :tone="CHIP[statusTone(sub.status)] ?? 'mute'">{{ t(`billing.statusName.${sub.status}`) }}</UiChip></template>

    <div v-if="(trialing && sub.trial) || (sub.cancel_at_period_end && !ended) || sub.open_invoice" class="flex flex-col gap-3 p-4">
      <UiAlert v-if="trialing && sub.trial" tone="info" :title="t(`billing.trial.daysLeft.${pluralForm(sub.trial.days_left, locale)}`, { n: formatNumber(sub.trial.days_left, locale) })">
        {{ t('billing.trial.included', { n: formatNumber(sub.trial.included_orders, locale), date: date(sub.trial.ends_at) }) }}
        <UiHelp :title="t('help.billingTrial.title')" :text="t('help.billingTrial.body')" :href="helpUrl('billing-trial', locale)" />
      </UiAlert>
      <UiAlert v-if="sub.cancel_at_period_end && !ended" tone="warning" :title="t('billing.cancel.scheduledTitle', { date: date(cancelDate(sub)) })">
        {{ t('billing.cancel.scheduledBody') }}
        <template v-if="canManage" #action><UiButton size="sm" variant="secondary" :loading="busy === 'resume'" @click="resume">{{ t('billing.resume.action') }}</UiButton></template>
      </UiAlert>
      <UiAlert v-if="sub.open_invoice" :tone="sub.status === 'past_due' ? 'warning' : 'info'" :title="t('billing.openInvoice.title', { amount: money(sub.open_invoice.amount_due, locale, sub.plan.currency) })">
        {{ t('billing.openInvoice.body', { number: sub.open_invoice.number, date: date(sub.open_invoice.due_at) }) }}
        <template #action>
          <UiButton v-if="canManage" size="sm" :loading="paying === sub.open_invoice.id" @click="pay(sub.open_invoice.id)">{{ t('billing.invoice.pay') }}</UiButton>
          <UiButton size="sm" variant="secondary" :to="{ path: '/settings/billing', query: { invoice: sub.open_invoice.id } }">{{ t('billing.invoice.view') }}</UiButton>
        </template>
      </UiAlert>
    </div>

    <SettingsRow :label="`${planLabel(sub.plan, locale)} · ${showsPrice ? `${price} ${t(`billing.per.${sub.interval}`)}` : t('billing.trial.free')}`" auto>
      <template #hint>
        {{ t(`billing.status.${line.key}`, { date: date(line.date), plan: planLabel(sub.plan, locale) }) }}
        <span v-if="sub.pending_change" class="block text-warning">{{ t('billing.plan.pending') }}: {{ t('billing.plan.pendingLine', { plan: planName(sub.pending_change.plan), interval: t(`billing.interval.${sub.pending_change.interval}`), date: date(sub.pending_change.at) }) }}</span>
        <span v-if="sub.renewal_note" class="block text-warning">{{ t('settingsUi.billing.keptPlan', { kept: planName(sub.renewal_note.kept), plan: planName(sub.renewal_note.plan), currency: sub.renewal_note.currency }) }}</span>
      </template>
      <UiButton v-if="canManage" variant="secondary" to="/settings/billing/plan">{{ t(ended || (trialing && !sub.plan_chosen) ? 'billing.plans.action.start' : 'settingsUi.billing.change') }}</UiButton>
    </SettingsRow>
    <SettingsRow :label="t('billing.method.title')" auto>
      <template #hint>
        <template v-if="sub.payment_method"><bdi dir="ltr">{{ sub.payment_method.brand ?? sub.payment_method.gateway }}<template v-if="sub.payment_method.last4"> •••• {{ sub.payment_method.last4 }}</template></bdi><template v-if="sub.payment_method.expires"> · {{ t('billing.method.expires', { date: sub.payment_method.expires }) }}</template></template>
        <template v-else>{{ t('billing.method.none') }}</template>
      </template>
      <UiButton v-if="canManage && sub.payment_method" size="sm" variant="danger-quiet" :loading="busy === 'method'" @click="removeMethod">{{ t('billing.method.remove') }}</UiButton>
    </SettingsRow>
    <SettingsRow :label="t('settingsUi.billing.coupon')">
      <template #hint>
        <template v-if="sub.coupon && coupon">
          <bdi class="font-mono" dir="ltr">{{ sub.coupon.code }}</bdi> · {{ t(`billing.coupon.${coupon.key}`, { value: coupon.value }) }} · {{ sub.coupon.invoices_left === null ? t('billing.coupon.forever') : t('billing.coupon.invoicesLeft', { n: formatNumber(sub.coupon.invoices_left, locale) }) }}
        </template>
        <template v-else>{{ t(canManage ? 'settingsUi.billing.noCouponOwner' : 'settingsUi.billing.noCoupon') }}</template>
      </template>
    </SettingsRow>
    <SettingsRow :label="t('billing.plan.credit')" :hint="t('settingsUi.billing.credit', { amount: money(sub.credit_balance, locale, sub.plan.currency) })" />
    <template v-if="!canManage" #footer>{{ t('billing.ownerOnly') }}</template>
  </SettingsCard>
</template>
