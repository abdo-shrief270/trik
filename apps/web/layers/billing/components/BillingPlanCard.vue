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
// a trial with no plan chosen has nothing to cancel: it simply ends
const canCancel = computed(() => props.canManage && !props.sub.cancel_at_period_end && (props.sub.status === 'active' || props.sub.status === 'past_due' || (props.sub.status === 'trialing' && props.sub.plan_chosen)))

const busy = ref<'cancel' | 'resume' | 'method' | null>(null)
async function cancel() {
  const ok = await confirm({
    title: t('billing.cancel.title'),
    body: t('billing.cancel.body', { date: date(cancelDate(props.sub)) }),
    confirmLabel: t('billing.cancel.confirm'),
    cancelLabel: t('billing.cancel.keep'),
    tone: 'danger',
  })
  if (!ok || busy.value) return
  busy.value = 'cancel'
  try {
    await call(useApi().POST('/billing/subscription/cancel', { params: inWorkspace() }))
    toast.success(t('billing.cancel.done', { date: date(cancelDate(props.sub)) }))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busy.value = null
    emit('changed')
  }
}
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
  <UiCard :title="t('billing.plan.title')">
    <template #help><UiHelp :title="t('help.billing.title')" :text="t('help.billing.body')" :href="helpUrl('billing', locale)" /></template>
    <template #actions><UiBadge :tone="statusTone(sub.status)">{{ t(`billing.statusName.${sub.status}`) }}</UiBadge></template>

    <p class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
      <span class="font-display text-h2 font-bold"><bdi>{{ planLabel(sub.plan, locale) }}</bdi></span>
      <span v-if="showsPrice" class="text-body text-muted"><bdi>{{ price }}</bdi> {{ t(`billing.per.${sub.interval}`) }}</span>
      <span v-else class="text-body text-muted">{{ t('billing.trial.free') }}</span>
    </p>
    <p class="mt-1 text-body text-muted">{{ t(`billing.status.${line.key}`, { date: date(line.date), plan: planLabel(sub.plan, locale) }) }}</p>

    <div class="mt-4 flex flex-col gap-3 empty:hidden">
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

    <dl class="mt-5 grid gap-x-6 gap-y-4 text-body sm:grid-cols-2">
      <div v-if="!ended">
        <dt class="text-caption text-muted">{{ t('billing.plan.period') }}</dt>
        <dd><bdi>{{ formatDate(sub.period.start, locale, 'long') }} – {{ formatDate(sub.period.end, locale, 'long') }}</bdi></dd>
      </div>
      <div v-if="sub.status === 'active' || sub.status === 'past_due'">
        <dt class="text-caption text-muted">{{ t(sub.cancel_at_period_end ? 'billing.plan.endsOn' : 'billing.plan.renewsOn') }}</dt>
        <dd>{{ date(sub.term_ends_at) }}</dd>
      </div>
      <div v-if="sub.pending_change">
        <dt class="text-caption text-muted">{{ t('billing.plan.pending') }}</dt>
        <dd>{{ t('billing.plan.pendingLine', { plan: planName(sub.pending_change.plan), interval: t(`billing.interval.${sub.pending_change.interval}`), date: date(sub.pending_change.at) }) }}</dd>
      </div>
      <div v-if="sub.coupon && coupon">
        <dt class="text-caption text-muted">{{ t('billing.coupon.label') }}</dt>
        <dd>
          <bdi class="font-mono" dir="ltr">{{ sub.coupon.code }}</bdi> · {{ t(`billing.coupon.${coupon.key}`, { value: coupon.value }) }}
          <span class="text-muted">· {{ sub.coupon.invoices_left === null ? t('billing.coupon.forever') : t('billing.coupon.invoicesLeft', { n: formatNumber(sub.coupon.invoices_left, locale) }) }}</span>
        </dd>
      </div>
      <div v-if="sub.credit_balance > 0">
        <dt class="text-caption text-muted">{{ t('billing.plan.credit') }}</dt>
        <dd><bdi>{{ money(sub.credit_balance, locale, sub.plan.currency) }}</bdi> <span class="text-muted">· {{ t('billing.plan.creditHint') }}</span></dd>
      </div>
      <div>
        <dt class="text-caption text-muted">{{ t('billing.method.title') }}</dt>
        <dd v-if="sub.payment_method" class="flex flex-wrap items-center gap-x-2 gap-y-1">
          <span><bdi dir="ltr">{{ sub.payment_method.brand ?? sub.payment_method.gateway }}<template v-if="sub.payment_method.last4"> •••• {{ sub.payment_method.last4 }}</template></bdi><template v-if="sub.payment_method.expires"> · {{ t('billing.method.expires', { date: sub.payment_method.expires }) }}</template></span>
          <UiButton v-if="canManage" size="sm" variant="ghost" :loading="busy === 'method'" @click="removeMethod">{{ t('billing.method.remove') }}</UiButton>
        </dd>
        <dd v-else class="text-muted">{{ t('billing.method.none') }}</dd>
      </div>
    </dl>

    <template v-if="canCancel || !canManage" #footer>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-caption text-muted">{{ t(canManage ? 'billing.cancel.hint' : 'billing.ownerOnly') }}</p>
        <UiButton v-if="canCancel" size="sm" variant="ghost" class="text-danger" :loading="busy === 'cancel'" @click="cancel">{{ t('billing.cancel.action') }}</UiButton>
      </div>
    </template>
  </UiCard>
</template>
